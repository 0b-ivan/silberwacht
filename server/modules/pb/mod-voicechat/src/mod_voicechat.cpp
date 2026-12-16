// mod-voicechat: eingebauter Voice-Chat des 3.3.5a-Clients für Gruppe, Schlachtzug und Schlachtfeld.
// Der Server verwaltet die Kanäle (Roster, Mikrofon, Stummschalten), der Client schickt seine Sprachpakete
// per UDP an die Adresse aus dem Roster. Das Relay hier leitet sie unverändert an die anderen aktiven
// Mitglieder desselben Kanals weiter – wie der alte Ascent-Voice-Server, nur im Worldserver statt als
// eigener Prozess. Protokoll nach CMaNGOS PR #668 (mangos-tbc, "Voice Chat support").
// Kanalverwaltung läuft komplett im Welt-Thread; Hooks aus anderen Threads landen in einer Warteschlange.
// Spracherkennung: Das Relay dekodiert die Pakete mit dem IPMR-Codec des Clients (src/spirit, siehe NOTICE.md),
// schneidet Sätze an Sprechpausen, ein Worker schickt sie an whisper-server, der Text geht als Gruppen-Chat
// des Sprechers ins Spiel – so reagieren die Bots (mod-pbc, ollama-chat) wie auf getippten Text.

#include "CharacterCache.h"
#include "Channel.h"
#include "ChannelMgr.h"
#include "Chat.h"
#include "Config.h"
#include "CryptoHash.h"
#include "Group.h"
#include "Log.h"
#include "ObjectAccessor.h"
#include "ObjectMgr.h"
#include "Opcodes.h"
#include "Player.h"
#include "ScriptMgr.h"
#include "SocialMgr.h"
#include "StringFormat.h"
#include "WorldPacket.h"
#include "WorldSession.h"
#include "WorldSessionMgr.h"

#include "ComSatSpirit.h"
#include "ipmr.h"

#include <boost/asio/connect.hpp>
#include <boost/asio/io_context.hpp>
#include <boost/asio/ip/tcp.hpp>
#include <boost/asio/ip/udp.hpp>
#include <boost/asio/post.hpp>
#include <boost/asio/steady_timer.hpp>
#include <boost/asio/write.hpp>

#include <algorithm>
#include <array>
#include <atomic>
#include <chrono>
#include <cmath>
#include <condition_variable>
#include <cstdio>
#include <cstring>
#include <deque>
#include <functional>
#include <map>
#include <memory>
#include <mutex>
#include <thread>
#include <unordered_map>
#include <vector>

using namespace Acore::ChatCommands;
using boost::asio::ip::tcp;
using boost::asio::ip::udp;

namespace
{
    // Kanaltypen wie im Client (CMSG_SET_ACTIVE_VOICE_CHANNEL, Roster)
    enum ChannelType : uint8
    {
        CHANNEL_CUSTOM = 0, // eigener Chat-Kanal mit Sprache – hier nur „Umgebung“ (SW-34 Nähe-Chat)
        CHANNEL_BG     = 1,
        CHANNEL_GROUP  = 2,
        CHANNEL_RAID   = 3,
        CHANNEL_NONE   = 4,
    };

    enum MemberFlags : uint8
    {
        MEMBER_ENABLED     = 0x04,
        MEMBER_FORCE_MUTED = 0x08, // vom Gruppenleiter stummgeschaltet
        MEMBER_MIC_MUTED   = 0x20, // Mikrofon im Client aus
        MEMBER_VOICED      = 0x40, // hat diesen Kanal als aktiven Sprachkanal gewählt
    };

    constexpr uint8 MAX_USER_ID = 250; // user_id ist ein Byte, 0 ist ungültig

    struct Config
    {
        bool enable = false;
        std::string bindAddress;
        uint16 port = 3724;
        std::string publicAddress;
        boost::asio::ip::address_v4::bytes_type publicIp{};
        bool ipReversed = true;      // Roster: IP-Bytes umgedreht (CMaNGOS)
        bool portBigEndian = false;  // Roster: Port in Netzwerk-Reihenfolge
        std::array<uint8, 6> rosterAddress{}; // IP + Port, so wie sie ins Roster kommen
        // Spieler von außen (über einen Tunnel, z. B. WireGuard zum Hetzner-Server) kommen mit der Adresse des
        // Tunnel-Endpunkts an und müssen ihre Sprache an die öffentliche Adresse schicken, nicht an die LAN-IP.
        std::string externalAddress;
        std::vector<std::string> externalPeers;
        std::array<uint8, 6> rosterAddressExternal{};
        bool hasExternal = false;
        bool botListeners = true;
        std::string captureFile;
        uint32 captureLimit = 0;
        std::string whisperUrl;      // whisper-server, z. B. http://host.docker.internal:8178/inference
        std::string whisperLanguage;
        std::string whisperPrompt;   // Hinweistext, die Namen der Gruppe kommen automatisch dazu
        uint32 minSpeechMs = 400;
        uint32 whisperTimeoutSec = 20;
        bool debug = false;
        bool proximity = false;          // SW-34: Kanal „Umgebung“ für den Nähe-Chat
        std::string proximityName = "Umgebung";
    } cfg;

    std::atomic<bool> relayActive{ false };       // Relay läuft – erst dann sieht der Client den Voice-Chat
    std::atomic<bool> transcribeEnabled{ false }; // Relay dekodiert Sprache für whisper (relay-Thread liest mit)
    std::atomic<uint32> utteranceGapMs{ 700 };    // so lange Stille beendet einen Satz
    // SW-34 Spike: Pakete dekodieren, filtern, neu kodieren statt unverändert weiterleiten
    std::atomic<bool> reencodeEnabled{ false };
    std::atomic<float> reencodePitch{ 0.0f };     // Halbtöne für alle weitergeleiteten Stimmen (Test)
    std::atomic<float> reencodePresence{ 8.0f };  // Präsenz-Anhebung bei 2 kHz in dB (Mikrofon-Ausgleich)

    void LoadReencodeOptions()
    {
        reencodeEnabled = sConfigMgr->GetOption<bool>("VoiceChat.Reencode", false);
        reencodePitch = std::clamp(sConfigMgr->GetOption<float>("VoiceChat.ReencodePitch", 0.0f), -12.0f, 12.0f);
        reencodePresence = std::clamp(sConfigMgr->GetOption<float>("VoiceChat.ReencodePresence", 8.0f), 0.0f, 15.0f);
    }

    // Paketsignatur wie im Client (ComSat::Network::ComputeSignature): HMAC-MD5 mit dem Schlüssel aus dem
    // Roster (16 Nullbytes) über das Paket ab Byte 4, die vier 32-Bit-Wörter des Digests per XOR gefaltet.
    // Der Client verwirft Pakete mit falscher Signatur – wer Nutzdaten oder Sprecher ändert, muss neu signieren.
    uint32 VoiceSignature(uint8 const* packet, std::size_t size)
    {
        static std::array<uint8, 16> const key{};
        std::array<uint8, 64> innerPad, outerPad;
        innerPad.fill(0x36);
        outerPad.fill(0x5C);
        for (std::size_t i = 0; i < key.size(); ++i)
        {
            innerPad[i] ^= key[i];
            outerPad[i] ^= key[i];
        }
        Acore::Crypto::MD5 inner;
        inner.UpdateData(innerPad.data(), innerPad.size());
        inner.UpdateData(packet + 4, size - 4);
        inner.Finalize();
        Acore::Crypto::MD5 outer;
        outer.UpdateData(outerPad.data(), outerPad.size());
        outer.UpdateData(inner.GetDigest().data(), inner.GetDigest().size());
        outer.Finalize();
        uint32 words[4];
        std::memcpy(words, outer.GetDigest().data(), sizeof(words));
        return words[0] ^ words[1] ^ words[2] ^ words[3];
    }

    void SignVoicePacket(uint8* packet, std::size_t size)
    {
        uint32 signature = VoiceSignature(packet, size);
        std::memcpy(packet, &signature, 4); // wie der Client: Speicherreihenfolge (x86/ARM little endian)
    }

    // Höhenausgleich vor dem Neu-Kodieren: y = x + k·(x − x[n−1]), +1,6 dB bei 1 kHz, +4 dB bei 2 kHz,
    // +6 dB bei 4 kHz für k = 0,5. Gleicht aus, was die zweite Kodierung (und das Tieferlegen) an Höhen
    // schluckt – sonst klingt die Stimme „wie mit einer Socke im Mund“ (Messung im Spike SW-34).
    struct Emphasis
    {
        float prev = 0.0f;

        void Process(int16_t* samples, std::size_t count, float k)
        {
            for (std::size_t n = 0; n < count; ++n)
            {
                float x = samples[n];
                samples[n] = int16_t(std::clamp(x + k * (x - prev), -32768.0f, 32767.0f));
                prev = x;
            }
        }
    };

    // Präsenz-Glocke bei 2 kHz (Güte 0,8, RBJ-Kochbuch). Mikrofone unter Wine kommen am Server rund 10 dB
    // zu dunkel im Bereich 1–3 kHz an (Messung Spike SW-34) – genau dort liegt die Verständlichkeit.
    struct Presence
    {
        double x1 = 0, x2 = 0, y1 = 0, y2 = 0;
        float gainDb = -1.0f;
        double b0 = 1, b1 = 0, b2 = 0, a1 = 0, a2 = 0;

        void Process(int16_t* samples, std::size_t count, float db)
        {
            if (db <= 0.0f)
                return;
            if (db != gainDb)
            {
                gainDb = db;
                double A = std::pow(10.0, db / 40.0), w = 2.0 * 3.14159265358979 * 2000.0 / 8000.0, alpha = std::sin(w) / (2.0 * 0.8);
                double a0 = 1.0 + alpha / A;
                b0 = (1.0 + alpha * A) / a0;
                b1 = -2.0 * std::cos(w) / a0;
                b2 = (1.0 - alpha * A) / a0;
                a1 = -2.0 * std::cos(w) / a0;
                a2 = (1.0 - alpha / A) / a0;
            }
            for (std::size_t n = 0; n < count; ++n)
            {
                double x = samples[n];
                double y = b0 * x + b1 * x1 + b2 * x2 - a1 * y1 - a2 * y2;
                x2 = x1; x1 = x; y2 = y1; y1 = y;
                samples[n] = int16_t(std::clamp(y, -32768.0, 32767.0));
            }
        }
    };

    // Tonhöhe ändern ohne Tempo: Verzögerungsleitung mit zwei Abgriffen, Hann-Überblendung über 40 ms,
    // kubische Interpolation (linear dämpft die Höhen). Läuft hier auf dem LPC-Restsignal (siehe unten).
    struct DelayShifter
    {
        static constexpr uint32 WINDOW = 320;
        static constexpr uint32 SIZE = 1024;
        std::array<float, SIZE> ring{};
        uint32 pos = 0;
        double phase = 0;

        float Next(float x, double ratio)
        {
            ring[pos % SIZE] = x;
            float acc = 0.0f;
            for (uint32 tap = 0; tap < 2; ++tap)
            {
                double p = std::fmod(phase + tap * WINDOW / 2.0, double(WINDOW));
                double delay = (ratio > 1.0 ? WINDOW - p : p) + 2.0;
                double readPos = double(pos) - delay;
                if (readPos < 1)
                    continue;
                uint32 i0 = uint32(readPos);
                float t = float(readPos - i0);
                float xm = ring[(i0 - 1) % SIZE], x0 = ring[i0 % SIZE], x1 = ring[(i0 + 1) % SIZE], x2 = ring[(i0 + 2) % SIZE];
                float c1 = 0.5f * (x1 - xm);
                float c2 = xm - 2.5f * x0 + 2.0f * x1 - 0.5f * x2;
                float c3 = 0.5f * (x2 - xm) + 1.5f * (x0 - x1);
                acc += (((c3 * t + c2) * t + c1) * t + x0) * float(0.5 - 0.5 * std::cos(2.0 * 3.14159265358979 * p / WINDOW));
            }
            ++pos;
            phase = std::fmod(phase + std::fabs(1.0 - ratio), double(WINDOW));
            return acc;
        }
    };

    // Tonhöhe ändern, Klangfarbe behalten: je 20-ms-Block LPC (Ordnung 10) schätzen, das Restsignal
    // (Eingang durch A(z)) in der Tonhöhe schieben und mit 1/A(z) wieder zusammensetzen. Ohne das wandern die
    // Formanten mit nach unten und die Stimme klingt dumpf („Socke im Mund“, Hörtest Spike SW-34).
    // Synthese mit den Koeffizienten des Vorblocks, weil der Schieber im Mittel um WINDOW/2 = 1 Block verzögert.
    struct PitchShifter
    {
        static constexpr int ORDER = 10;
        static constexpr int BLOCK = 160;
        static constexpr int WIN = 320;
        std::array<float, WIN> hist{};
        std::array<float, ORDER> inMem{}, outMem{}, prevA{};
        DelayShifter shifter;

        void Reset() { *this = PitchShifter(); }

        static void Lpc(float const* x, int n, float* a)
        {
            double r[ORDER + 1];
            for (int k = 0; k <= ORDER; ++k)
            {
                double sum = 0;
                for (int i = k; i < n; ++i)
                    sum += double(x[i]) * x[i - k];
                r[k] = sum;
            }
            r[0] = r[0] * 1.0001 + 1e-3; // Rauschzuschlag gegen instabile Pole
            for (int k = 1; k <= ORDER; ++k)
                r[k] *= std::exp(-0.5 * std::pow(2.0 * 3.14159265358979 * 60.0 * k / 8000.0, 2)); // Lag-Fenster 60 Hz
            double c[ORDER + 1] = { 1.0 };
            double tmp[ORDER + 1];
            double err = r[0];
            for (int i = 1; i <= ORDER; ++i) // Levinson-Durbin
            {
                double acc = r[i];
                for (int j = 1; j < i; ++j)
                    acc += c[j] * r[i - j];
                double k = -acc / err;
                for (int j = 0; j <= i; ++j)
                    tmp[j] = c[j];
                for (int j = 1; j < i; ++j)
                    c[j] = tmp[j] + k * tmp[i - j];
                c[i] = k;
                err *= 1.0 - k * k;
                if (err <= 0)
                    break;
            }
            for (int k = 0; k < ORDER; ++k)
                a[k] = float(c[k + 1]);
        }

        void Process(int16_t* samples, std::size_t count, float semitones)
        {
            if (semitones == 0.0f)
                return;
            double const ratio = std::pow(2.0, semitones / 12.0);
            for (std::size_t off = 0; off + BLOCK <= count; off += BLOCK)
            {
                std::copy(hist.begin() + BLOCK, hist.end(), hist.begin());
                for (int i = 0; i < BLOCK; ++i)
                    hist[WIN - BLOCK + i] = samples[off + i];
                float windowed[WIN];
                for (int i = 0; i < WIN; ++i)
                    windowed[i] = hist[i] * float(0.5 - 0.5 * std::cos(2.0 * 3.14159265358979 * (i + 0.5) / WIN));
                float a[ORDER];
                Lpc(windowed, WIN, a);

                for (int i = 0; i < BLOCK; ++i)
                {
                    float x = samples[off + i];
                    float residual = x;
                    for (int k = 0; k < ORDER; ++k)
                        residual += a[k] * inMem[k];
                    for (int k = ORDER - 1; k > 0; --k)
                        inMem[k] = inMem[k - 1];
                    inMem[0] = x;

                    float y = shifter.Next(residual, ratio);
                    for (int k = 0; k < ORDER; ++k)
                        y -= prevA[k] * outMem[k];
                    for (int k = ORDER - 1; k > 0; --k)
                        outMem[k] = outMem[k - 1];
                    outMem[0] = y;
                    samples[off + i] = int16_t(std::clamp(y, -32768.0f, 32767.0f));
                }
                std::copy(a, a + ORDER, prevA.begin());
            }
        }
    };

    void LoadTranscribeOptions()
    {
        cfg.whisperUrl = sConfigMgr->GetOption<std::string>("VoiceChat.WhisperUrl", "");
        cfg.whisperLanguage = sConfigMgr->GetOption<std::string>("VoiceChat.WhisperLanguage", "de");
        cfg.whisperPrompt = sConfigMgr->GetOption<std::string>("VoiceChat.WhisperPrompt", "");
        cfg.minSpeechMs = sConfigMgr->GetOption<uint32>("VoiceChat.MinSpeechMs", 400);
        cfg.whisperTimeoutSec = std::max<uint32>(3, sConfigMgr->GetOption<uint32>("VoiceChat.WhisperTimeoutSeconds", 20));
        utteranceGapMs = std::max<uint32>(200, sConfigMgr->GetOption<uint32>("VoiceChat.UtteranceGapMs", 700));
        transcribeEnabled = sConfigMgr->GetOption<bool>("VoiceChat.Transcribe", false) && !cfg.whisperUrl.empty();
    }

    // Byte-Reihenfolge von IP und Port im Roster ist nicht dokumentiert: CMaNGOS dreht die IP um,
    // WowPacketParser liest sie in Netzwerk-Reihenfolge. Beides per Config umschaltbar (reload config).
    void EncodeAddress(std::array<uint8, 6>& out, boost::asio::ip::address_v4::bytes_type const& ip)
    {
        for (std::size_t i = 0; i < 4; ++i)
            out[i] = cfg.ipReversed ? ip[3 - i] : ip[i];
        out[4] = uint8(cfg.portBigEndian ? cfg.port >> 8 : cfg.port & 0xFF);
        out[5] = uint8(cfg.portBigEndian ? cfg.port & 0xFF : cfg.port >> 8);
    }

    void EncodeRosterAddress()
    {
        EncodeAddress(cfg.rosterAddress, cfg.publicIp);
    }

    // VoiceChat.ExternalAddress + VoiceChat.ExternalPeers (Komma-Liste der Absender-IPs, die als "von außen" gelten)
    void LoadExternalOptions()
    {
        cfg.hasExternal = false;
        cfg.externalPeers.clear();
        cfg.externalAddress = sConfigMgr->GetOption<std::string>("VoiceChat.ExternalAddress", "");
        std::string peers = sConfigMgr->GetOption<std::string>("VoiceChat.ExternalPeers", "");
        std::string cur;
        for (char c : peers + ",")
        {
            if (c == ',' || c == ' ')
            {
                if (!cur.empty())
                    cfg.externalPeers.push_back(cur);
                cur.clear();
            }
            else
                cur += c;
        }
        if (cfg.externalAddress.empty() || cfg.externalPeers.empty())
            return;

        boost::system::error_code ec;
        boost::asio::ip::address_v4 ip = boost::asio::ip::make_address_v4(cfg.externalAddress, ec);
        if (ec)
        {
            LOG_ERROR("server.loading", "[VoiceChat] VoiceChat.ExternalAddress '{}' ist keine IPv4-Adresse", cfg.externalAddress);
            return;
        }
        EncodeAddress(cfg.rosterAddressExternal, ip.to_bytes());
        cfg.hasExternal = true;
        LOG_INFO("server.loading", "[VoiceChat] Spieler über {} sprechen an {}:{}", peers, cfg.externalAddress, cfg.port);
    }

    std::array<uint8, 6> const& RosterAddressFor(Player* player)
    {
        if (cfg.hasExternal && player->GetSession())
        {
            std::string const& remote = player->GetSession()->GetRemoteAddress();
            for (std::string const& peer : cfg.externalPeers)
                if (remote == peer)
                    return cfg.rosterAddressExternal;
        }
        return cfg.rosterAddress;
    }

    void LoadRosterOptions()
    {
        cfg.ipReversed = sConfigMgr->GetOption<bool>("VoiceChat.RosterIpReversed", true);
        cfg.portBigEndian = sConfigMgr->GetOption<bool>("VoiceChat.RosterPortBigEndian", false);
        EncodeRosterAddress();
        LoadExternalOptions();
        LOG_INFO("server.loading", "[VoiceChat] Roster-Adresse {:02x} {:02x} {:02x} {:02x} : {:02x} {:02x}",
            cfg.rosterAddress[0], cfg.rosterAddress[1], cfg.rosterAddress[2], cfg.rosterAddress[3], cfg.rosterAddress[4], cfg.rosterAddress[5]);
    }

    bool LoadConfig()
    {
        cfg.enable = sConfigMgr->GetOption<bool>("VoiceChat.Enable", false);
        cfg.bindAddress = sConfigMgr->GetOption<std::string>("VoiceChat.BindAddress", "0.0.0.0");
        cfg.port = sConfigMgr->GetOption<uint16>("VoiceChat.Port", 3724);
        cfg.publicAddress = sConfigMgr->GetOption<std::string>("VoiceChat.PublicAddress", "127.0.0.1");
        cfg.debug = sConfigMgr->GetOption<bool>("VoiceChat.Debug", false);
        cfg.botListeners = sConfigMgr->GetOption<bool>("VoiceChat.BotListeners", true);
        cfg.captureFile = sConfigMgr->GetOption<std::string>("VoiceChat.CaptureFile", "");
        cfg.captureLimit = sConfigMgr->GetOption<uint32>("VoiceChat.CaptureLimit", 3000);
        cfg.proximity = sConfigMgr->GetOption<bool>("VoiceChat.Proximity.Enable", false);
        cfg.proximityName = sConfigMgr->GetOption<std::string>("VoiceChat.Proximity.Channel", "Umgebung");
        LoadTranscribeOptions();
        LoadReencodeOptions();

        boost::system::error_code ec;
        boost::asio::ip::address_v4 ip = boost::asio::ip::make_address_v4(cfg.publicAddress, ec);
        if (ec)
        {
            LOG_ERROR("server.loading", "[VoiceChat] VoiceChat.PublicAddress '{}' ist keine IPv4-Adresse", cfg.publicAddress);
            return false;
        }
        cfg.publicIp = ip.to_bytes(); // Netzwerk-Reihenfolge, 127.0.0.1 = 7F 00 00 01
        LoadRosterOptions();
        return true;
    }

    // ---------------------------------------------------------------- UDP-Relay
    // Paket: [0..3] Signatur (HMAC-MD5, siehe VoiceSignature), [4] user_id, [5..6] channel_id, danach Sprachdaten.
    // 7-Byte-Pakete melden nur die Absenderadresse an, alles andere geht an die aktiven Mitglieder.
    class UdpRelay
    {
    public:
        ~UdpRelay() { Stop(); }

        bool Start(std::string const& address, uint16 port)
        {
            Stop();
            boost::system::error_code ec;
            udp::endpoint endpoint(boost::asio::ip::make_address(address, ec), port);
            if (ec)
            {
                LOG_ERROR("server.loading", "[VoiceChat] VoiceChat.BindAddress '{}' ungültig: {}", address, ec.message());
                return false;
            }

            _io.restart();
            _socket = std::make_unique<udp::socket>(_io);
            _socket->open(endpoint.protocol(), ec);
            if (!ec)
                _socket->bind(endpoint, ec);
            if (ec)
            {
                LOG_ERROR("server.loading", "[VoiceChat] UDP {}:{} nicht nutzbar: {}", address, port, ec.message());
                _socket.reset();
                return false;
            }

            if (!cfg.captureFile.empty() && cfg.captureLimit)
            {
                _capture = std::fopen(cfg.captureFile.c_str(), "a");
                if (_capture)
                    LOG_INFO("server.loading", "[VoiceChat] Mitschnitt der ersten {} UDP-Pakete nach {}", cfg.captureLimit, cfg.captureFile);
                else
                    LOG_ERROR("server.loading", "[VoiceChat] Mitschnitt-Datei {} nicht beschreibbar", cfg.captureFile);
            }
            _started = std::chrono::steady_clock::now();

            _tables.assign(sizeof(SPIRIT_IPMR_TABLES) + 16, 0);
            if (SPIRIT_IP_MR_V3_1_GenerateTables(_tables.data()))
            {
                LOG_ERROR("server.loading", "[VoiceChat] IPMR-Tabellen nicht erzeugt – keine Spracherkennung");
                _tables.clear();
            }
            _speech.clear();
            _flushTimer = std::make_unique<boost::asio::steady_timer>(_io);
            ArmFlush();

            Receive();
            _thread = std::thread([this] { _io.run(); });
            return true;
        }

        // Fertige Sätze (8 kHz PCM) eines Sprechers; wird im Relay-Thread aufgerufen
        void SetUtteranceHandler(std::function<void(uint16, uint8, std::vector<int16_t>&&)> handler)
        {
            _onUtterance = std::move(handler);
        }

        void Stop()
        {
            _io.stop();
            if (_thread.joinable())
                _thread.join();
            if (_socket)
            {
                boost::system::error_code ec;
                _socket->close(ec);
                _socket.reset();
            }
            if (_capture)
            {
                std::fclose(_capture);
                _capture = nullptr;
            }
            _flushTimer.reset();
            _speech.clear();
            _voices.clear();
            _echo.reset();
            std::lock_guard<std::mutex> guard(_lock);
            _channels.clear();
        }

        void SetSlot(uint16 channel, uint8 userId, bool enabled, bool voiced, bool muted)
        {
            std::lock_guard<std::mutex> guard(_lock);
            Slot& slot = _channels[channel][userId];
            if (!enabled)
            {
                slot = Slot();
                return;
            }
            slot.enabled = true;
            slot.voiced = voiced;
            slot.muted = muted;
        }

        void RemoveChannel(uint16 channel)
        {
            {
                std::lock_guard<std::mutex> guard(_lock);
                _channels.erase(channel);
            }
            boost::asio::post(_io, [this, channel]
            {
                for (auto itr = _voices.begin(); itr != _voices.end();)
                    itr = (itr->first >> 8) == channel ? _voices.erase(itr) : std::next(itr);
            });
        }

        // Echo-Probe: den nächsten Satz dieses Sprechers gefiltert aufnehmen und ihm danach zurückspielen,
        // als käme er von echoId (Bot-Zuhörer im selben Kanal). Aufruf aus dem Welt-Thread.
        void ArmProbe(uint16 channel, uint8 userId, uint8 echoId, float semitones)
        {
            boost::asio::post(_io, [this, channel, userId, echoId, semitones]
            {
                Voice& v = _voices[(uint32(channel) << 8) | userId];
                v.probeArmed = true;
                v.probeRecording = false;
                v.probeSemis = semitones;
                v.echoId = echoId;
                v.probe.clear();
            });
        }

        uint64 Reencoded() const { return _reencoded; }
        uint64 Echoed() const { return _echoed; }
        uint64 BadSignature() const { return _badSignature; }
        uint64 Forwarded() const { return _forwarded; }
        uint64 Received() const { return _received; }
        uint64 Registered() const { return _registered; }
        uint64 Rejected() const { return _rejected; }

    private:
        struct Slot
        {
            bool enabled = false;
            bool voiced = false;
            bool muted = false;
            bool hasAddress = false;
            udp::endpoint address;
        };

        void Receive()
        {
            _socket->async_receive_from(boost::asio::buffer(_buffer), _sender, [this](boost::system::error_code const& ec, std::size_t bytes)
            {
                if (ec == boost::asio::error::operation_aborted)
                    return;
                if (!ec)
                    Handle(bytes);
                Receive();
            });
        }

        // Rohpakete für die Codec-Analyse: Millisekunden seit Start, Absender, Länge, Bytes in Hex
        void Capture(std::size_t bytes)
        {
            if (!_capture || _received > cfg.captureLimit)
                return;

            auto ms = std::chrono::duration_cast<std::chrono::milliseconds>(std::chrono::steady_clock::now() - _started).count();
            std::fprintf(_capture, "%lld %s:%u %zu ", static_cast<long long>(ms), _sender.address().to_string().c_str(), uint32(_sender.port()), bytes);
            for (std::size_t i = 0; i < bytes; ++i)
                std::fprintf(_capture, "%02x", _buffer[i]);
            std::fputc('\n', _capture);
            std::fflush(_capture);
        }

        void Handle(std::size_t bytes)
        {
            ++_received;
            Capture(bytes);
            if (bytes < 7)
            {
                ++_rejected;
                return;
            }

            uint8 userId = _buffer[4];
            uint16 channel = uint16(_buffer[5]) | uint16(_buffer[6] << 8);
            if (!userId || userId >= MAX_USER_ID)
            {
                ++_rejected;
                return;
            }

            std::lock_guard<std::mutex> guard(_lock);
            auto itr = _channels.find(channel);
            if (itr == _channels.end())
            {
                ++_rejected;
                return;
            }

            std::array<Slot, MAX_USER_ID>& slots = itr->second;
            Slot& self = slots[userId];
            if (!self.enabled)
            {
                ++_rejected;
                return;
            }

            if (bytes == 7)
            {
                self.address = _sender;
                self.hasAddress = true;
                ++_registered;
                return;
            }

            // nur vom angemeldeten Absender, sonst könnte jeder fremde Slots bespielen
            if (self.muted || !self.voiced || !self.hasAddress || self.address != _sender)
            {
                ++_rejected;
                return;
            }

            Decode(channel, userId, bytes);

            std::size_t outBytes = 0;
            uint32 key = (uint32(channel) << 8) | userId;
            auto voice = _voices.find(key);
            bool probe = voice != _voices.end() && (voice->second.probeArmed || voice->second.probeRecording);
            if (reencodeEnabled || probe)
                outBytes = Transcode(key, bytes);
            bool replaced = reencodeEnabled && outBytes;

            for (uint8 i = 1; i < MAX_USER_ID; ++i)
            {
                Slot const& other = slots[i];
                if (i == userId || !other.enabled || !other.voiced || !other.hasAddress)
                    continue;

                boost::system::error_code ec;
                if (replaced)
                    _socket->send_to(boost::asio::buffer(_out.data(), outBytes), other.address, 0, ec);
                else
                    _socket->send_to(boost::asio::buffer(_buffer.data(), bytes), other.address, 0, ec);
                if (!ec)
                    ++_forwarded;
            }

            if (probe && !_echo)
                _echoTarget[key] = self.address;
        }

        // Paket dekodieren, Tonhöhe ändern, mit dem Encoder des Clients neu kodieren. Der Kopf (Bytes 0..8)
        // bleibt, nur die Nutzdaten ändern sich. Ergebnis in _out, Rückgabe: Länge oder 0.
        // Encoder und Decoder je Sprecher starten bei jedem Satz neu, wie der Decoder der Spracherkennung.
        std::size_t Transcode(uint32 key, std::size_t bytes)
        {
            if (_tables.empty() || bytes <= 9)
                return 0;

            Voice& v = _voices[key];
            auto now = std::chrono::steady_clock::now();
            if (v.codec.empty() || now - v.last > std::chrono::milliseconds(utteranceGapMs.load()))
            {
                v.codec.assign(sizeof(SPIRIT_IPMR_STATE) + 16, 0);
                SPIRIT_IP_MR_V3_1_Init(v.codec.data(), _tables.data());
                v.pitch.Reset();
                v.emphasis = Emphasis();
                v.presence = Presence();
                if (v.probeArmed)
                {
                    v.probeArmed = false;
                    v.probeRecording = true;
                    v.probe.clear();
                }
            }
            v.last = now;

            uint32 bits = std::min<uint32>(uint32(bytes - 9) * 8, 960);
            int16_t block[800] = {};
            SPIRIT_IPMR_PARAMS params{ 0, 0, 1 };
            SPIRIT_IPMR_STREAM in{ _buffer.data() + 9, 0, (bits + 7) / 8 };
            uint8* pcm = reinterpret_cast<uint8*>(block);
            for (int i = 0; i < 5 && bits - in.m_bits >= 72; ++i, pcm += 320)
                if (SPIRIT_IP_MR_V3_1_Decode(v.codec.data(), pcm, &params, &in, 0))
                    break;

            float semis = v.probeRecording ? v.probeSemis : reencodePitch.load();
            v.pitch.Process(block, 800, semis);
            v.presence.Process(block, 800, reencodePresence.load());
            v.emphasis.Process(block, 800, std::min(1.0f, 0.5f + 0.1f * std::max(0.0f, -semis)));

            std::fill(_out.begin(), _out.end(), 0);
            std::memcpy(_out.data(), _buffer.data(), 9);
            SPIRIT_IPMR_STREAM out{ _out.data() + 9, 0, 120 };
            pcm = reinterpret_cast<uint8*>(block);
            for (int i = 0; i < 5; ++i, pcm += 320)
            {
                SPIRIT_IPMR_PARAMS encParams{ 0, 0, 1 };
                SPIRIT_IPMR_INFO info{};
                if (SPIRIT_IP_MR_V3_1_Encode(v.codec.data(), pcm, &encParams, &out, &info))
                    return 0;
            }
            std::size_t size = 9 + (out.m_bits + 7) / 8;
            uint32 incoming;
            std::memcpy(&incoming, _buffer.data(), 4);
            if (incoming != VoiceSignature(_buffer.data(), bytes))
                ++_badSignature; // Prüfung der eigenen Signatur-Rechnung am Original
            SignVoicePacket(_out.data(), size);
            ++_reencoded;

            if (v.probeRecording && v.probe.size() < 300) // höchstens 30 s
                v.probe.emplace_back(_out.begin(), _out.begin() + size);
            return size;
        }

        // Aufgenommenen Satz im 100-ms-Takt an den Sprecher zurückschicken, mit echoId als Sprecher
        void StartEcho(uint32 key, uint8 echoId, std::vector<std::vector<uint8>>&& packets)
        {
            auto target = _echoTarget.find(key);
            if (packets.empty() || target == _echoTarget.end())
                return;
            _echo = std::make_unique<Echo>();
            _echo->to = target->second;
            _echo->packets = std::move(packets);
            for (auto& pkt : _echo->packets)
            {
                pkt[4] = echoId;
                SignVoicePacket(pkt.data(), pkt.size());
            }
            _echo->timer = std::make_unique<boost::asio::steady_timer>(_io);
            SendEcho();
        }

        void SendEcho()
        {
            if (!_echo)
                return;
            if (_echo->next >= _echo->packets.size())
            {
                _echo.reset();
                return;
            }
            boost::system::error_code ec;
            auto const& pkt = _echo->packets[_echo->next++];
            _socket->send_to(boost::asio::buffer(pkt.data(), pkt.size()), _echo->to, 0, ec);
            if (!ec)
                ++_echoed;
            _echo->timer->expires_after(std::chrono::milliseconds(100));
            _echo->timer->async_wait([this](boost::system::error_code const& error)
            {
                if (!error)
                    SendEcho();
            });
        }

        // Nutzdaten ab Byte 9: [0..3] Signatur, [4] Talker, [5..6] Kanal, [7..8] Sequenz, dann ein 100-ms-Block
        // aus fünf 20-ms-Rahmen. Dekodierschleife wie ComSatSoundCODEC.cpp (DecompressEncodedData).
        void Decode(uint16 channel, uint8 userId, std::size_t bytes)
        {
            constexpr std::size_t MAX_UTTERANCE_SAMPLES = 8000 * 30;
            if (!transcribeEnabled || _tables.empty() || bytes <= 9)
                return;

            Speech& speech = _speech[(uint32(channel) << 8) | userId];
            if (speech.pcm.empty())
            {
                speech.state.assign(sizeof(SPIRIT_IPMR_STATE) + 16, 0); // neuer Satz, frischer Decoder
                SPIRIT_IP_MR_V3_1_Init(speech.state.data(), _tables.data());
            }
            speech.last = std::chrono::steady_clock::now();
            if (speech.pcm.size() >= MAX_UTTERANCE_SAMPLES)
                return;

            uint32 bits = std::min<uint32>(uint32(bytes - 9) * 8, 960);
            int16_t block[800] = {};
            SPIRIT_IPMR_PARAMS params{ 0, 0, 1 };
            SPIRIT_IPMR_STREAM stream{ _buffer.data() + 9, 0, (bits + 7) / 8 };
            uint8* out = reinterpret_cast<uint8*>(block);
            for (int i = 0; i < 5 && bits - stream.m_bits >= 72; ++i, out += 320)
                if (SPIRIT_IP_MR_V3_1_Decode(speech.state.data(), out, &params, &stream, 0))
                    break;
            speech.pcm.insert(speech.pcm.end(), block, block + 800);
        }

        void ArmFlush()
        {
            _flushTimer->expires_after(std::chrono::milliseconds(200));
            _flushTimer->async_wait([this](boost::system::error_code const& ec)
            {
                if (ec)
                    return;
                FlushIdle();
                ArmFlush();
            });
        }

        // Satzende: kein Paket mehr seit UtteranceGapMs (Sprechtaste losgelassen)
        void FlushIdle()
        {
            auto now = std::chrono::steady_clock::now();
            auto gap = std::chrono::milliseconds(utteranceGapMs.load());
            for (auto& [key, v] : _voices)
            {
                if (!v.probeRecording || now - v.last < gap || _echo)
                    continue;
                v.probeRecording = false;
                StartEcho(key, v.echoId, std::move(v.probe));
                v.probe.clear();
            }
            for (auto& [key, speech] : _speech)
            {
                if (speech.pcm.empty() || now - speech.last < gap)
                    continue;
                std::vector<int16_t> pcm;
                pcm.swap(speech.pcm);
                if (_onUtterance)
                    _onUtterance(uint16(key >> 8), uint8(key & 0xFF), std::move(pcm));
            }
        }

        struct Speech
        {
            std::vector<uint8> state;
            std::vector<int16_t> pcm;
            std::chrono::steady_clock::time_point last;
        };

        // Neu-Kodieren je Sprecher (SW-34). codec enthält Decoder und Encoder des Clients.
        struct Voice
        {
            std::vector<uint8> codec;
            PitchShifter pitch;
            Emphasis emphasis;
            Presence presence;
            std::chrono::steady_clock::time_point last;
            bool probeArmed = false;     // .voice probe: nächster Satz wird aufgenommen
            bool probeRecording = false;
            float probeSemis = 0.0f;
            uint8 echoId = 0;
            std::vector<std::vector<uint8>> probe;
        };

        struct Echo
        {
            udp::endpoint to;
            std::vector<std::vector<uint8>> packets;
            std::size_t next = 0;
            std::unique_ptr<boost::asio::steady_timer> timer;
        };

        boost::asio::io_context _io;
        std::unique_ptr<udp::socket> _socket;
        udp::endpoint _sender;
        std::array<uint8, 4096> _buffer{};
        std::thread _thread;
        std::mutex _lock;
        std::unordered_map<uint16, std::array<Slot, MAX_USER_ID>> _channels;
        std::atomic<uint64> _forwarded{ 0 };
        std::atomic<uint64> _received{ 0 };   // alle UDP-Pakete, auch verworfene
        std::atomic<uint64> _registered{ 0 }; // 7-Byte-Anmeldungen
        std::atomic<uint64> _rejected{ 0 };   // unbekannter Kanal/Slot, stumm, fremder Absender
        std::FILE* _capture = nullptr;
        std::chrono::steady_clock::time_point _started;
        std::vector<uint8> _tables;                     // IPMR-Tabellen, einmal pro Start
        std::unordered_map<uint32, Speech> _speech;     // nach (Kanal << 8 | Slot), nur Relay-Thread
        std::unique_ptr<boost::asio::steady_timer> _flushTimer;
        std::function<void(uint16, uint8, std::vector<int16_t>&&)> _onUtterance;
        std::array<uint8, 160> _out{};                  // neu kodiertes Paket
        std::unordered_map<uint32, Voice> _voices;      // nach (Kanal << 8 | Slot), nur Relay-Thread
        std::unordered_map<uint32, udp::endpoint> _echoTarget;
        std::unique_ptr<Echo> _echo;                    // höchstens eine Echo-Probe gleichzeitig
        std::atomic<uint64> _reencoded{ 0 };
        std::atomic<uint64> _echoed{ 0 };
        std::atomic<uint64> _badSignature{ 0 };
    };

    UdpRelay relay;

    // ---------------------------------------------------------------- Kanäle (nur Welt-Thread)
    struct Member
    {
        ObjectGuid guid;
        uint8 userId = 0;
        uint8 flags = MEMBER_ENABLED;
        bool listener = false; // Bot als Zuhörer: steht im Roster, bekommt selbst keine Pakete

        bool Has(uint8 flag) const { return (flags & flag) != 0; }
        void Set(uint8 flag, bool on) { flags = on ? (flags | flag) : (flags & ~flag); }
    };

    struct VoiceChannel
    {
        uint16 id = 0;
        uint64 sessionId = 0;
        ChannelType type = CHANNEL_GROUP;
        ObjectGuid group;                    // Gruppe, Schlachtzug oder Schlachtfeld-Schlachtzug
        std::string name;                    // nur CHANNEL_CUSTOM: Name des Chat-Kanals
        TeamId team = TEAM_NEUTRAL;          // nur CHANNEL_CUSTOM: Chat-Kanäle sind je Fraktion getrennt
        std::map<uint8, Member> members;     // nach user_id
        // vergebene user_ids, nie neu vergeben: sonst zeigt der Client beim neuen Sprecher den alten Namen
        std::array<ObjectGuid, MAX_USER_ID> ids{};
    };

    struct SessionVoice
    {
        bool voice = false;  // Voice-Chat in den Client-Optionen an
        bool mic = false;    // Mikrofon an
        uint16 active = 0;   // gewählter Sprachkanal
    };

    std::map<uint16, VoiceChannel> channels;
    std::unordered_map<uint32, SessionVoice> sessions; // nach Account-ID
    uint16 nextChannelId = 1;
    uint64 nextSessionId = 0;

    std::mutex queueLock;
    std::vector<std::function<void()>> deferred;

    void Defer(std::function<void()> fn)
    {
        std::lock_guard<std::mutex> guard(queueLock);
        deferred.push_back(std::move(fn));
    }

    // Echter Client: die Sitzung des Accounts im SessionMgr. Bot-Sitzungen (auch Altbots auf
    // demselben Account) sind dort nicht eingetragen.
    bool IsRealClient(Player* player)
    {
        WorldSession* session = player->GetSession();
        return session && sWorldSessionMgr->FindSession(session->GetAccountId()) == session;
    }

    // Voice-Zustand des echten Clients – Bot-Sitzungen auf demselben Account zählen nicht
    SessionVoice* VoiceOf(Player* player)
    {
        if (!IsRealClient(player))
            return nullptr;
        auto itr = sessions.find(player->GetSession()->GetAccountId());
        return itr != sessions.end() && itr->second.voice ? &itr->second : nullptr;
    }

    void ResetActive(Player* player, uint16 channelId)
    {
        auto itr = sessions.find(player->GetSession()->GetAccountId());
        if (itr != sessions.end() && itr->second.active == channelId)
            itr->second.active = 0;
    }

    // Gruppe, deren Sprachkanal der Spieler für Gruppe/Schlachtzug bzw. Schlachtfeld benutzt
    Group* GroupFor(Player* player, bool battleground)
    {
        if (battleground)
        {
            Group* group = player->GetGroup();
            return group && (group->isBGGroup() || group->isBFGroup()) ? group : nullptr;
        }
        Group* group = player->GetOriginalGroup();
        if (!group)
            group = player->GetGroup();
        return group && !group->isBGGroup() && !group->isBFGroup() ? group : nullptr;
    }

    VoiceChannel* ChannelById(uint16 id)
    {
        auto itr = channels.find(id);
        return itr != channels.end() ? &itr->second : nullptr;
    }

    VoiceChannel* ChannelOf(ObjectGuid group)
    {
        for (auto& [id, ch] : channels)
            if (ch.group == group)
                return &ch;
        return nullptr;
    }

    Member* MemberOf(VoiceChannel& ch, ObjectGuid guid)
    {
        for (auto& [userId, m] : ch.members)
            if (m.guid == guid)
                return &m;
        return nullptr;
    }

    // Kanal lebt nur, solange ein echter Client drin ist – Bot-Zuhörer allein halten ihn nicht
    bool HasSpeakers(VoiceChannel const& ch)
    {
        for (auto const& [userId, m] : ch.members)
            if (!m.listener)
                return true;
        return false;
    }

    void SyncRelay(VoiceChannel const& ch, Member const& m)
    {
        relay.SetSlot(ch.id, m.userId, true, m.Has(MEMBER_VOICED), m.Has(MEMBER_MIC_MUTED) || m.Has(MEMBER_FORCE_MUTED));
    }

    void SendAvailable(VoiceChannel const& ch, Player* player)
    {
        WorldPacket data(SMSG_AVAILABLE_VOICE_CHANNEL, 8 + 1 + 1 + 8);
        data << uint64(ch.sessionId);
        data << uint8(ch.type);
        if (ch.type == CHANNEL_CUSTOM)
            data << ch.name;  // eigener Kanal: Name des Chat-Kanals, nullterminiert (CMaNGOS)
        else
            data << uint8(0); // Kanalname leer
        data << player->GetGUID();
        player->SendDirectMessage(&data);
    }

    // "Voice-Server verbunden" – CMaNGOS schickt das allen beim Verbinden mit dem Voice-Server,
    // ohne bleibt der Sprachchat im Client offline und er sendet kein UDP
    void SendVoiceStatus(WorldSession* session)
    {
        WorldPacket data(SMSG_VOICE_CHAT_STATUS, 1);
        data << uint8(1);
        session->SendPacket(&data);
    }

    void SendLeave(VoiceChannel const& ch, Player* player)
    {
        WorldPacket data(SMSG_VOICE_SESSION_LEAVE, 16);
        data << player->GetGUID();
        data << uint64(ch.sessionId);
        player->SendDirectMessage(&data);
    }

    // Jedes Mitglied bekommt sich selbst zuerst, dann die anderen.
    // Standard: nur an Mitglieder, die den Kanal aktiv gewählt haben; toAll = an alle; only = nur an diesen Spieler.
    void SendRoster(VoiceChannel const& ch, bool toAll = false, ObjectGuid only = ObjectGuid::Empty)
    {
        std::vector<std::pair<Member const*, Player*>> online;
        for (auto const& [userId, m] : ch.members)
            if (Player* player = ObjectAccessor::FindConnectedPlayer(m.guid))
                online.emplace_back(&m, player);

        static std::array<uint8, 16> const key{}; // Verschlüsselung unbekannt, alle Clients bekommen denselben Schlüssel

        for (auto const& [self, player] : online)
        {
            if (self->listener)
                continue;
            bool send = toAll || (only ? player->GetGUID() == only : self->Has(MEMBER_VOICED));
            if (!send)
                continue;

            WorldPacket data(SMSG_VOICE_SESSION_ROSTER_UPDATE, 32 + online.size() * 11);
            data << uint64(ch.sessionId);
            data << uint16(ch.id);
            data << uint8(ch.type);
            if (ch.type == CHANNEL_CUSTOM)
                data << ch.name;
            else
                data << uint8(0); // Kanalname leer
            data.append(key.data(), key.size());
            std::array<uint8, 6> const& address = RosterAddressFor(player);
            data.append(address.data(), address.size());
            data << uint8(online.size());

            data << player->GetGUID();
            data << uint8(self->userId);
            data << uint8(self->flags);

            for (auto const& [other, otherPlayer] : online)
            {
                if (other == self)
                    continue;
                data << otherPlayer->GetGUID();
                data << uint8(other->userId);
                data << uint8(0x80);
                data << uint8(other->flags);
            }
            player->SendDirectMessage(&data);
        }
    }

    uint8 AllocateId(VoiceChannel& ch, ObjectGuid guid)
    {
        for (uint8 i = 1; i < MAX_USER_ID; ++i)
        {
            if (ch.ids[i] == guid)
                return i;
            if (!ch.ids[i])
            {
                ch.ids[i] = guid;
                return i;
            }
        }
        return 0;
    }

    void AddMember(VoiceChannel& ch, Player* player, bool announce = true)
    {
        SessionVoice* voice = VoiceOf(player);
        if (!voice || MemberOf(ch, player->GetGUID()))
            return;

        uint8 userId = AllocateId(ch, player->GetGUID());
        if (!userId)
        {
            WorldPacket full(SMSG_VOICESESSION_FULL, 0);
            player->SendDirectMessage(&full);
            return;
        }

        Member& m = ch.members[userId];
        m.guid = player->GetGUID();
        m.userId = userId;
        m.flags = MEMBER_ENABLED;
        m.Set(MEMBER_MIC_MUTED, !voice->mic);
        SyncRelay(ch, m);

        if (cfg.debug)
            LOG_INFO("server.loading", "[VoiceChat] {} -> Kanal {} (Slot {})", player->GetName(), ch.id, userId);

        if (announce)
            SendRoster(ch);
        SendAvailable(ch, player);
    }

    // Bots der Gruppe als Zuhörer eintragen. Ohne Gegenüber im Roster schickt der Client keine
    // Sprachpakete, und später soll der Server für die Bots mithören. Gibt zurück, ob jemand dazukam.
    bool SyncListeners(VoiceChannel& ch, Group* group)
    {
        if (!cfg.botListeners)
            return false;

        bool added = false;
        for (GroupReference* itr = group->GetFirstMember(); itr != nullptr; itr = itr->next())
        {
            Player* bot = itr->GetSource();
            if (!bot || IsRealClient(bot) || MemberOf(ch, bot->GetGUID()))
                continue;
            Group* current = GroupFor(bot, ch.type == CHANNEL_BG);
            if (!current || current->GetGUID() != ch.group)
                continue;

            uint8 userId = AllocateId(ch, bot->GetGUID());
            if (!userId)
                break;

            Member& m = ch.members[userId];
            m.guid = bot->GetGUID();
            m.userId = userId;
            m.flags = MEMBER_ENABLED | MEMBER_VOICED;
            m.listener = true;
            SyncRelay(ch, m);
            added = true;

            if (cfg.debug)
                LOG_INFO("server.loading", "[VoiceChat] Bot {} hört in Kanal {} zu (Slot {})", bot->GetName(), ch.id, userId);
        }
        return added;
    }

    void RemoveMember(VoiceChannel& ch, ObjectGuid guid)
    {
        Member* m = MemberOf(ch, guid);
        if (!m)
            return;

        Player* player = ObjectAccessor::FindConnectedPlayer(guid);
        if (player && !m->listener)
        {
            SendLeave(ch, player);
            ResetActive(player, ch.id);
        }

        relay.SetSlot(ch.id, m->userId, false, false, false);
        ch.members.erase(m->userId);
        if (!ch.members.empty())
            SendRoster(ch);
    }

    void DeleteChannel(uint16 id)
    {
        VoiceChannel* ch = ChannelById(id);
        if (!ch)
            return;

        for (auto const& [userId, m] : ch->members)
        {
            if (m.listener)
                continue;
            if (Player* player = ObjectAccessor::FindConnectedPlayer(m.guid))
            {
                SendLeave(*ch, player);
                ResetActive(player, id);
            }
        }

        if (cfg.debug)
            LOG_INFO("server.loading", "[VoiceChat] Kanal {} gelöscht", id);

        relay.RemoveChannel(id);
        channels.erase(id);
    }

    void RemoveFromAll(ObjectGuid guid)
    {
        std::vector<uint16> empty;
        for (auto& [id, ch] : channels)
        {
            RemoveMember(ch, guid);
            if (!HasSpeakers(ch))
                empty.push_back(id);
        }
        for (uint16 id : empty)
            DeleteChannel(id);
    }

    // Kanal der Gruppe öffnen (beim ersten Mal mit allen Voice-Nutzern der Gruppe) und den Spieler aufnehmen
    VoiceChannel* JoinGroupChannel(Group* group, Player* player)
    {
        if (VoiceChannel* ch = ChannelOf(group->GetGUID()))
        {
            bool joined = !MemberOf(*ch, player->GetGUID());
            AddMember(*ch, player, false);
            if (SyncListeners(*ch, group) || joined)
                SendRoster(*ch);
            return ch;
        }

        while (!nextChannelId || channels.count(nextChannelId))
            ++nextChannelId;

        VoiceChannel& ch = channels[nextChannelId];
        ch.id = nextChannelId++;
        ch.sessionId = ++nextSessionId;
        ch.type = (group->isBGGroup() || group->isBFGroup()) ? CHANNEL_BG : (group->isRaidGroup() ? CHANNEL_RAID : CHANNEL_GROUP);
        ch.group = group->GetGUID();

        for (GroupReference* itr = group->GetFirstMember(); itr != nullptr; itr = itr->next())
            if (Player* member = itr->GetSource())
                AddMember(ch, member, false);

        if (ch.members.empty())
        {
            DeleteChannel(ch.id);
            return nullptr;
        }
        SyncListeners(ch, group);

        if (cfg.debug)
            LOG_INFO("server.loading", "[VoiceChat] Kanal {} (Typ {}) für Gruppe {} mit {} Mitgliedern", ch.id, uint32(ch.type), ch.group.GetCounter(), ch.members.size());

        SendRoster(ch);
        return &ch;
    }

    // ---------------------------------------------------------------- Kanal „Umgebung“ (SW-34 Nähe-Chat)
    // Ein eigener Sprachkanal hängt wie bei CMaNGOS (PR #668) an einem Chat-Kanal mit CHANNEL_FLAG_VOICE
    // (Core-Patch 0009). Der Client kann nur einen Sprachkanal aktiv haben; „Umgebung“ ist der für den
    // Nähe-Chat. Stufe 2a: alle der Fraktion im selben Kanal, die Reichweite kommt in 2b im Relay.
    VoiceChannel* ProximityChannel(TeamId team, bool create)
    {
        for (auto& [id, ch] : channels)
            if (ch.type == CHANNEL_CUSTOM && ch.team == team && ch.name == cfg.proximityName)
                return &ch;
        if (!create)
            return nullptr;

        while (!nextChannelId || channels.count(nextChannelId))
            ++nextChannelId;
        VoiceChannel& ch = channels[nextChannelId];
        ch.id = nextChannelId++;
        ch.sessionId = ++nextSessionId;
        ch.type = CHANNEL_CUSTOM;
        ch.name = cfg.proximityName;
        ch.team = team;
        if (cfg.debug)
            LOG_INFO("server.loading", "[VoiceChat] Kanal {} „{}“ für Fraktion {}", ch.id, ch.name, uint32(team));
        return &ch;
    }

    // Bots der Gruppe des Spielers hören in der Umgebung zu, damit sein Client überhaupt sendet
    bool SyncProximityListeners(VoiceChannel& ch, Player* player)
    {
        Group* group = player->GetGroup();
        if (!cfg.botListeners || !group)
            return false;
        bool added = false;
        for (GroupReference* itr = group->GetFirstMember(); itr != nullptr; itr = itr->next())
        {
            Player* bot = itr->GetSource();
            if (!bot || IsRealClient(bot) || MemberOf(ch, bot->GetGUID()) || bot->GetTeamId() != ch.team)
                continue;
            uint8 userId = AllocateId(ch, bot->GetGUID());
            if (!userId)
                break;
            Member& m = ch.members[userId];
            m.guid = bot->GetGUID();
            m.userId = userId;
            m.flags = MEMBER_ENABLED | MEMBER_VOICED;
            m.listener = true;
            SyncRelay(ch, m);
            added = true;
        }
        return added;
    }

    void JoinProximity(Player* player)
    {
        if (!cfg.proximity || !VoiceOf(player))
            return;

        // Chat-Kanal mit Sprach-Flag – das Flag muss vor dem Beitritt stehen, der Client liest es aus YOU_JOINED
        TeamId team = player->GetTeamId();
        if (ChannelMgr* mgr = ChannelMgr::forTeam(team))
        {
            if (Channel* chat = mgr->GetJoinChannel(cfg.proximityName, 0))
            {
                chat->SetVoice(true);
                if (!chat->HasMember(player->GetGUID()))
                    chat->JoinChannel(player, "");
            }
        }

        VoiceChannel* ch = ProximityChannel(team, true);
        bool joined = !MemberOf(*ch, player->GetGUID());
        AddMember(*ch, player, false);
        if (SyncProximityListeners(*ch, player) || joined)
            SendRoster(*ch);
    }

    // Mit „Umgebung“ gibt es keinen eigenen Gruppenkanal: Der Client hat nur einen aktiven Sprachkanal und
    // sprang sonst von selbst zurück auf „Gruppe“. Die Gruppe hört sich in der Umgebung über Funk (Stufe 2b).
    void JoinAvailable(Player* player)
    {
        if (!VoiceOf(player))
            return;
        if (cfg.proximity)
        {
            JoinProximity(player);
            return;
        }
        for (bool battleground : { false, true })
            if (Group* group = GroupFor(player, battleground))
                JoinGroupChannel(group, player);
    }

    // ---------------------------------------------------------------- Spracherkennung (whisper-server)
    struct TranscriptJob
    {
        ObjectGuid speaker;
        std::vector<int16_t> pcm; // 8 kHz mono
        std::string url;
        std::string language;
        std::string prompt;
        uint32 timeoutSec = 20;
    };

    // WAV 16 kHz (whisper rechnet intern damit), Stützwerte linear verdoppelt
    std::string BuildWav16k(std::vector<int16_t> const& pcm8k)
    {
        std::vector<int16_t> pcm;
        pcm.reserve(pcm8k.size() * 2);
        for (std::size_t i = 0; i < pcm8k.size(); ++i)
        {
            int32 next = i + 1 < pcm8k.size() ? pcm8k[i + 1] : pcm8k[i];
            pcm.push_back(pcm8k[i]);
            pcm.push_back(int16_t((int32(pcm8k[i]) + next) / 2));
        }

        auto put32 = [](std::string& s, uint32 v) { for (int i = 0; i < 4; ++i) s.push_back(char((v >> (8 * i)) & 0xFF)); };
        auto put16 = [](std::string& s, uint16 v) { s.push_back(char(v & 0xFF)); s.push_back(char(v >> 8)); };
        uint32 dataSize = uint32(pcm.size() * 2);
        std::string wav = "RIFF";
        put32(wav, 36 + dataSize);
        wav += "WAVEfmt ";
        put32(wav, 16); put16(wav, 1); put16(wav, 1); put32(wav, 16000); put32(wav, 32000); put16(wav, 2); put16(wav, 16);
        wav += "data";
        put32(wav, dataSize);
        wav.append(reinterpret_cast<char const*>(pcm.data()), dataSize);
        return wav;
    }

    // Wert eines JSON-Strings ("text": "...") inklusive \uXXXX-Escapes
    std::string JsonString(std::string const& json, std::string const& key)
    {
        std::size_t pos = json.find("\"" + key + "\"");
        if (pos == std::string::npos || (pos = json.find(':', pos)) == std::string::npos || (pos = json.find('"', pos)) == std::string::npos)
            return {};

        std::string out;
        for (++pos; pos < json.size() && json[pos] != '"'; ++pos)
        {
            if (json[pos] != '\\' || pos + 1 >= json.size())
            {
                out.push_back(json[pos]);
                continue;
            }
            char esc = json[++pos];
            if (esc == 'n' || esc == 'r' || esc == 't')
                out.push_back(' ');
            else if (esc == 'u' && pos + 4 < json.size())
            {
                uint32 cp = std::strtoul(json.substr(pos + 1, 4).c_str(), nullptr, 16);
                pos += 4;
                if (cp < 0x80)
                    out.push_back(char(cp));
                else if (cp < 0x800)
                {
                    out.push_back(char(0xC0 | (cp >> 6)));
                    out.push_back(char(0x80 | (cp & 0x3F)));
                }
                else
                {
                    out.push_back(char(0xE0 | (cp >> 12)));
                    out.push_back(char(0x80 | ((cp >> 6) & 0x3F)));
                    out.push_back(char(0x80 | (cp & 0x3F)));
                }
            }
            else
                out.push_back(esc);
        }
        return out;
    }

    // POST multipart/form-data an whisper-server (nur http, z. B. http://host.docker.internal:8178/inference)
    bool PostToWhisper(TranscriptJob const& job, std::string& text, std::string& error)
    {
        std::string rest = job.url;
        if (rest.rfind("http://", 0) != 0)
        {
            error = "WhisperUrl muss mit http:// beginnen";
            return false;
        }
        rest = rest.substr(7);
        std::size_t slash = rest.find('/');
        std::string hostPort = rest.substr(0, slash);
        std::string path = slash == std::string::npos ? "/" : rest.substr(slash);
        std::size_t colon = hostPort.rfind(':');
        std::string host = hostPort.substr(0, colon);
        std::string port = colon == std::string::npos ? "80" : hostPort.substr(colon + 1);

        std::string const boundary = "----modvoicechat7d3f";
        auto field = [&](std::string const& name, std::string const& value)
        {
            return "--" + boundary + "\r\nContent-Disposition: form-data; name=\"" + name + "\"\r\n\r\n" + value + "\r\n";
        };
        std::string body = "--" + boundary + "\r\nContent-Disposition: form-data; name=\"file\"; filename=\"speech.wav\"\r\nContent-Type: audio/wav\r\n\r\n";
        body += BuildWav16k(job.pcm);
        body += "\r\n";
        body += field("response_format", "json");
        body += field("temperature", "0.0");
        if (!job.language.empty())
            body += field("language", job.language);
        if (!job.prompt.empty())
            body += field("prompt", job.prompt);
        body += "--" + boundary + "--\r\n";

        std::string request = "POST " + path + " HTTP/1.1\r\nHost: " + hostPort + "\r\nContent-Type: multipart/form-data; boundary=" + boundary +
            "\r\nContent-Length: " + std::to_string(body.size()) + "\r\nConnection: close\r\n\r\n";

        boost::asio::io_context io;
        tcp::socket socket(io);
        boost::system::error_code ec;
        tcp::resolver::results_type endpoints = tcp::resolver(io).resolve(host, port, ec);
        if (ec)
        {
            error = "Adresse " + host + ": " + ec.message();
            return false;
        }

        std::string response;
        std::array<char, 4096> chunk;
        std::function<void()> readMore = [&]
        {
            socket.async_read_some(boost::asio::buffer(chunk), [&](boost::system::error_code const& readEc, std::size_t n)
            {
                response.append(chunk.data(), n);
                if (!readEc)
                    readMore();
                else if (readEc != boost::asio::error::eof)
                    ec = readEc;
            });
        };
        boost::asio::async_connect(socket, endpoints, [&](boost::system::error_code const& connectEc, tcp::endpoint const&)
        {
            if (connectEc)
            {
                ec = connectEc;
                return;
            }
            std::array<boost::asio::const_buffer, 2> buffers{ boost::asio::buffer(request), boost::asio::buffer(body) };
            boost::asio::async_write(socket, buffers, [&](boost::system::error_code const& writeEc, std::size_t)
            {
                if (writeEc)
                    ec = writeEc;
                else
                    readMore();
            });
        });

        io.run_for(std::chrono::seconds(job.timeoutSec));
        if (!io.stopped())
        {
            error = "keine Antwort nach " + std::to_string(job.timeoutSec) + " s";
            return false;
        }
        if (ec)
        {
            error = ec.message();
            return false;
        }

        std::size_t headerEnd = response.find("\r\n\r\n");
        if (response.compare(0, 12, "HTTP/1.1 200") != 0 || headerEnd == std::string::npos)
        {
            error = "Antwort: " + response.substr(0, std::min<std::size_t>(response.find('\r'), 80));
            return false;
        }
        text = JsonString(response.substr(headerEnd + 4), "text");
        return true;
    }

    void HandleTranscript(ObjectGuid speaker, std::string text);

    // Ein Worker-Thread, damit whisper weder Welt- noch Relay-Thread aufhält
    class Transcriber
    {
    public:
        ~Transcriber() { Stop(); }

        void Start()
        {
            if (_thread.joinable())
                return;
            _stop = false;
            _thread = std::thread([this] { Run(); });
        }

        void Stop()
        {
            {
                std::lock_guard<std::mutex> guard(_lock);
                _stop = true;
                _jobs.clear();
            }
            _wake.notify_all();
            if (_thread.joinable())
                _thread.join();
        }

        void Submit(TranscriptJob job)
        {
            {
                std::lock_guard<std::mutex> guard(_lock);
                if (_jobs.size() >= 8) // whisper hängt hinterher – lieber verwerfen als Minuten später antworten
                {
                    ++_dropped;
                    return;
                }
                _jobs.push_back(std::move(job));
            }
            _wake.notify_one();
        }

        std::string Status()
        {
            std::lock_guard<std::mutex> guard(_lock);
            std::string status = Acore::StringFormat("{} erkannt, {} fehlgeschlagen, {} verworfen", _done, _failed, _dropped);
            if (!_lastError.empty())
                status += " | letzter Fehler: " + _lastError;
            return status;
        }

    private:
        void Run()
        {
            for (;;)
            {
                TranscriptJob job;
                {
                    std::unique_lock<std::mutex> lock(_lock);
                    _wake.wait(lock, [this] { return _stop || !_jobs.empty(); });
                    if (_stop)
                        return;
                    job = std::move(_jobs.front());
                    _jobs.pop_front();
                }

                std::string text, error;
                bool ok = PostToWhisper(job, text, error);
                {
                    std::lock_guard<std::mutex> guard(_lock);
                    if (ok)
                        ++_done;
                    else
                    {
                        ++_failed;
                        _lastError = error;
                    }
                }
                if (!ok)
                {
                    LOG_ERROR("server.loading", "[VoiceChat] whisper: {}", error);
                    continue;
                }
                ObjectGuid speaker = job.speaker;
                Defer([speaker, text] { HandleTranscript(speaker, text); });
            }
        }

        std::thread _thread;
        std::mutex _lock;
        std::condition_variable _wake;
        std::deque<TranscriptJob> _jobs;
        bool _stop = false;
        uint64 _done = 0, _failed = 0, _dropped = 0;
        std::string _lastError;
    };

    Transcriber transcriber;

    // whisper erfindet bei Stille oder Rauschen gern Abspanntexte
    bool IsHallucination(std::string const& lower)
    {
        static char const* const phrases[] = { "untertitel", "amara.org", "zdf", "vielen dank fürs zuschauen", "vielen dank für's zuschauen",
            "bis zum nächsten mal", "copyright", "swr ", "[", "*" };
        for (char const* phrase : phrases)
            if (lower.find(phrase) != std::string::npos)
                return true;
        return false;
    }

    // Satz fertig (Welt-Thread): Sprecher bestimmen, Namen der Gruppe als Hinweis an whisper
    void HandleUtterance(uint16 channelId, uint8 userId, std::vector<int16_t> pcm)
    {
        VoiceChannel* ch = ChannelById(channelId);
        auto itr = ch ? ch->members.find(userId) : decltype(ch->members)::iterator();
        if (!ch || itr == ch->members.end() || itr->second.listener)
            return;

        if (pcm.size() < std::size_t(cfg.minSpeechMs) * 8)
            return;

        // leise Sätze (Rauschen, versehentlicher Tastendruck) gar nicht erst verschicken
        double loudest = 0;
        for (std::size_t off = 0; off + 800 <= pcm.size(); off += 800)
        {
            double energy = 0;
            for (std::size_t i = off; i < off + 800; ++i)
                energy += double(pcm[i]) * pcm[i];
            loudest = std::max(loudest, std::sqrt(energy / 800));
        }
        if (loudest < 200)
            return;

        Player* speaker = ObjectAccessor::FindConnectedPlayer(itr->second.guid);
        if (!speaker)
            return;

        std::string prompt = cfg.whisperPrompt;
        if (Group* group = GroupFor(speaker, ch->type == CHANNEL_BG))
        {
            std::string names;
            for (GroupReference* ref = group->GetFirstMember(); ref != nullptr; ref = ref->next())
                if (Player* member = ref->GetSource())
                    names += (names.empty() ? "" : ", ") + member->GetName();
            if (!names.empty())
                prompt = names + ". " + prompt;
        }

        TranscriptJob job;
        job.speaker = speaker->GetGUID();
        job.pcm = std::move(pcm);
        job.url = cfg.whisperUrl;
        job.language = cfg.whisperLanguage;
        job.prompt = prompt;
        job.timeoutSec = cfg.whisperTimeoutSec;
        if (cfg.debug)
            LOG_INFO("server.loading", "[VoiceChat] {}: {:.1f} s Sprache an whisper", speaker->GetName(), job.pcm.size() / 8000.0);
        transcriber.Submit(std::move(job));
    }

    // Erkannter Text als Chat des Sprechers – derselbe Weg wie getippter Text, also reagieren alle Bot-Module
    void HandleTranscript(ObjectGuid speakerGuid, std::string text)
    {
        // Links und Steuerzeichen raus, sonst wirft die Link-Prüfung des Cores den Spieler raus
        std::string clean;
        for (char c : text)
            if (c != '|' && static_cast<unsigned char>(c) >= 0x20)
                clean.push_back(c);
        std::size_t first = clean.find_first_not_of(" ");
        if (first == std::string::npos)
            return;
        clean = clean.substr(first, clean.find_last_not_of(" ") - first + 1);
        if (clean.size() > 255)
            clean.resize(255);

        std::string lower = clean;
        std::transform(lower.begin(), lower.end(), lower.begin(), [](unsigned char c) { return std::tolower(c); });
        if (IsHallucination(lower) || lower.find_first_of("abcdefghijklmnopqrstuvwxyz0123456789") == std::string::npos)
        {
            if (cfg.debug)
                LOG_INFO("server.loading", "[VoiceChat] whisper verworfen: {}", clean);
            return;
        }

        Player* speaker = ObjectAccessor::FindConnectedPlayer(speakerGuid);
        if (!speaker || !speaker->IsInWorld())
            return;

        uint32 type = CHAT_MSG_SAY;
        if (Group* group = speaker->GetGroup())
            type = group->isRaidGroup() ? CHAT_MSG_RAID : CHAT_MSG_PARTY;
        uint32 language = speaker->GetTeamId() == TEAM_ALLIANCE ? LANG_COMMON : LANG_ORCISH;

        LOG_INFO("server.loading", "[VoiceChat] {} sagt: {}", speaker->GetName(), clean);
        WorldPacket* packet = new WorldPacket(CMSG_MESSAGECHAT, 8 + clean.size() + 1);
        *packet << type;
        *packet << language;
        *packet << clean;
        speaker->GetSession()->QueuePacket(packet);
    }

    // ---------------------------------------------------------------- Client-Pakete
    void HandleSessionEnable(uint32 accountId, bool voice, bool mic)
    {
        SessionVoice& state = sessions[accountId];
        bool wasEnabled = state.voice;
        state.voice = voice;
        state.mic = mic;

        WorldSession* session = sWorldSessionMgr->FindSession(accountId);
        Player* player = session ? session->GetPlayer() : nullptr;
        if (cfg.debug)
            LOG_INFO("server.loading", "[VoiceChat] Account {}: Voice {}, Mikrofon {}", accountId, voice ? "an" : "aus", mic ? "an" : "aus");
        if (session && voice)
            SendVoiceStatus(session);
        if (!player)
            return;

        if (!voice)
        {
            RemoveFromAll(player->GetGUID());
            state.active = 0;
            return;
        }

        if (!wasEnabled)
            JoinAvailable(player);

        if (VoiceChannel* ch = ChannelById(state.active))
        {
            if (Member* m = MemberOf(*ch, player->GetGUID()); m && m->Has(MEMBER_MIC_MUTED) == mic)
            {
                m->Set(MEMBER_MIC_MUTED, !mic);
                SyncRelay(*ch, *m);
                SendRoster(*ch);
            }
        }
    }

    void Devoice(VoiceChannel& ch, Player* player)
    {
        Member* m = MemberOf(ch, player->GetGUID());
        if (!m || !m->Has(MEMBER_VOICED))
            return;

        m->Set(MEMBER_VOICED, false);
        SyncRelay(ch, *m);
        SendRoster(ch, false, player->GetGUID()); // der Spieler selbst sieht den Kanal grau
        SendRoster(ch);                           // die anderen sehen ihn nicht mehr sprechen
    }

    void HandleSetActive(Player* player, uint32 type, std::string const& name)
    {
        SessionVoice* voice = VoiceOf(player);
        if (!voice)
            return;

        VoiceChannel* target = nullptr;
        if (type == CHANNEL_CUSTOM)
        {
            if (!cfg.proximity || name != cfg.proximityName)
                return; // andere eigene Chat-Kanäle: nicht unterstützt
            JoinProximity(player);
            target = ProximityChannel(player->GetTeamId(), false);
            if (!target)
                return;
        }
        else if ((type == CHANNEL_GROUP || type == CHANNEL_RAID || type == CHANNEL_BG) && cfg.proximity)
        {
            JoinProximity(player);
            target = ProximityChannel(player->GetTeamId(), false);
            if (!target)
                return;
        }
        else if (type == CHANNEL_GROUP || type == CHANNEL_RAID || type == CHANNEL_BG)
        {
            Group* group = GroupFor(player, type == CHANNEL_BG);
            if (!group)
                return;
            target = JoinGroupChannel(group, player);
            if (!target)
                return;
        }
        else if (type != CHANNEL_NONE)
            return;

        VoiceChannel* current = ChannelById(voice->active);
        if (current && current == target)
        {
            SendRoster(*target);
            return;
        }

        if (current)
            Devoice(*current, player);
        voice->active = 0;
        if (!target)
            return;

        Member* m = MemberOf(*target, player->GetGUID());
        if (!m)
            return;

        m->Set(MEMBER_VOICED, true);
        m->Set(MEMBER_MIC_MUTED, !voice->mic);
        SyncRelay(*target, *m);
        SendRoster(*target);
        voice->active = target->id;

        if (cfg.debug)
            LOG_INFO("server.loading", "[VoiceChat] {} spricht in Kanal {}", player->GetName(), target->id);
    }

    // Leiter/Assistent schaltet ein Gruppenmitglied für alle stumm
    void HandlePartySilence(Player* player, ObjectGuid target, bool silence)
    {
        Group* group = player->GetGroup();
        if (!group || !group->IsMember(target))
            return;
        if (!group->IsLeader(player->GetGUID()) && !group->IsAssistant(player->GetGUID()))
            return;

        VoiceChannel* ch = ChannelOf(group->GetGUID());
        Member* m = ch ? MemberOf(*ch, target) : nullptr;
        if (!m || m->Has(MEMBER_FORCE_MUTED) == silence)
            return;

        m->Set(MEMBER_FORCE_MUTED, silence);
        SyncRelay(*ch, *m);
        SendRoster(*ch);
    }

    // Sprach-Ignorieren: wie Ignorieren, sperrt aber nur die Stimme (Social-Flag MUTED, filtert der Client)
    void HandleAddVoiceIgnore(Player* player, std::string name)
    {
        ObjectGuid target;
        if (normalizePlayerName(name))
            target = sCharacterCache->GetCharacterGuidByName(name);

        FriendsResult result = FRIEND_MUTE_NOT_FOUND;
        if (target == player->GetGUID())
            result = FRIEND_MUTE_SELF;
        else if (target)
            result = player->GetSocial()->AddToSocialList(target, SOCIAL_FLAG_MUTED) ? FRIEND_MUTE_ADDED : FRIEND_MUTE_FULL;

        sSocialMgr->SendFriendStatus(player, result, target, false);
    }

    void HandleDelVoiceIgnore(Player* player, ObjectGuid target)
    {
        player->GetSocial()->RemoveFromSocialList(target, SOCIAL_FLAG_MUTED);
        sSocialMgr->SendFriendStatus(player, FRIEND_MUTE_REMOVED, target, false);
    }

    void HandleClientPacket(uint32 accountId, WorldPacket& packet)
    {
        WorldSession* session = sWorldSessionMgr->FindSession(accountId);
        if (!session)
            return;

        try
        {
            if (packet.GetOpcode() == CMSG_VOICE_SESSION_ENABLE)
            {
                uint8 voice, mic;
                packet >> voice >> mic;
                HandleSessionEnable(accountId, voice, mic);
                return;
            }

            Player* player = session->GetPlayer();
            if (!player || !player->IsInWorld())
                return;

            switch (packet.GetOpcode())
            {
                case CMSG_SET_ACTIVE_VOICE_CHANNEL:
                {
                    uint32 type;
                    std::string name;
                    packet >> type;
                    if (type == CHANNEL_CUSTOM)
                        packet >> name; // eigener Kanal: Name des Chat-Kanals
                    if (cfg.debug)
                        LOG_INFO("server.loading", "[VoiceChat] {} wählt Sprachkanal Typ {} „{}“", player->GetName(), type, name);
                    HandleSetActive(player, type, name);
                    break;
                }
                case CMSG_PARTY_SILENCE:
                case CMSG_PARTY_UNSILENCE:
                {
                    ObjectGuid target;
                    packet >> target;
                    HandlePartySilence(player, target, packet.GetOpcode() == CMSG_PARTY_SILENCE);
                    break;
                }
                case CMSG_ADD_VOICE_IGNORE:
                {
                    std::string name;
                    packet >> name;
                    HandleAddVoiceIgnore(player, name);
                    break;
                }
                case CMSG_DEL_VOICE_IGNORE:
                {
                    ObjectGuid target;
                    packet >> target;
                    HandleDelVoiceIgnore(player, target);
                    break;
                }
                default:
                    break;
            }
        }
        catch (ByteBufferException const&)
        {
            LOG_ERROR("server.loading", "[VoiceChat] Fehlerhaftes Paket {} von Account {}", packet.GetOpcode(), accountId);
        }
    }

    // Jede Sekunde: Abgemeldete und Gruppenwechsler entfernen, Gruppe -> Schlachtzug, fehlende Mitglieder aufnehmen
    void Sweep()
    {
        std::vector<uint16> empty;
        for (auto& [id, ch] : channels)
        {
            Group* group = nullptr;
            std::vector<ObjectGuid> gone;
            for (auto const& [userId, m] : ch.members)
            {
                Player* player = ObjectAccessor::FindConnectedPlayer(m.guid);
                bool valid = player && !player->GetSession()->PlayerLogout() && (m.listener ? cfg.botListeners : VoiceOf(player) != nullptr);
                if (!valid)
                {
                    gone.push_back(m.guid);
                    continue;
                }
                if (ch.type == CHANNEL_CUSTOM)
                {
                    if (!cfg.proximity || player->GetTeamId() != ch.team)
                        gone.push_back(m.guid);
                    continue;
                }
                if (cfg.proximity)
                {
                    gone.push_back(m.guid); // mit „Umgebung“ keine eigenen Gruppenkanäle
                    continue;
                }
                Group* current = GroupFor(player, ch.type == CHANNEL_BG);
                if (!current || current->GetGUID() != ch.group)
                    gone.push_back(m.guid);
                else
                    group = current;
            }

            for (ObjectGuid guid : gone)
                RemoveMember(ch, guid);

            if (!HasSpeakers(ch))
                empty.push_back(id);
            else if (group)
            {
                if (ch.type == CHANNEL_GROUP && group->isRaidGroup())
                {
                    ch.type = CHANNEL_RAID;
                    SyncListeners(ch, group);
                    SendRoster(ch, true);
                }
                else if (SyncListeners(ch, group))
                    SendRoster(ch);
            }
        }
        for (uint16 id : empty)
            DeleteChannel(id);

        for (auto const& [accountId, state] : sessions)
        {
            if (!state.voice)
                continue;
            if (WorldSession* session = sWorldSessionMgr->FindSession(accountId))
                if (Player* player = session->GetPlayer(); player && player->IsInWorld())
                    JoinAvailable(player);
        }
    }

    bool IsVoiceOpcode(uint16 opcode)
    {
        switch (opcode)
        {
            case CMSG_VOICE_SESSION_ENABLE:
            case CMSG_SET_ACTIVE_VOICE_CHANNEL:
            case CMSG_PARTY_SILENCE:
            case CMSG_PARTY_UNSILENCE:
            case CMSG_ADD_VOICE_IGNORE:
            case CMSG_DEL_VOICE_IGNORE:
                return true;
            default:
                return false;
        }
    }
}

class VoiceChatWorld : public WorldScript
{
public:
    VoiceChatWorld() : WorldScript("VoiceChatWorld", {
        WORLDHOOK_ON_AFTER_CONFIG_LOAD,
        WORLDHOOK_ON_STARTUP,
        WORLDHOOK_ON_UPDATE,
        WORLDHOOK_ON_SHUTDOWN,
    }) {}

    void OnAfterConfigLoad(bool reload) override
    {
        if (reload)
        {
            // Bind-Adresse/Port gelten erst nach Neustart, die Roster-Kodierung sofort
            cfg.debug = sConfigMgr->GetOption<bool>("VoiceChat.Debug", false);
            LoadRosterOptions();
            LoadTranscribeOptions();
            LoadReencodeOptions();
            Defer([]
            {
                for (auto const& [id, ch] : channels)
                    SendRoster(ch, true);
            });
            return;
        }
        if (!LoadConfig())
            cfg.enable = false;
    }

    void OnStartup() override
    {
        if (!cfg.enable)
        {
            LOG_INFO("server.loading", "[VoiceChat] aus");
            return;
        }
        nextSessionId = uint64(time(nullptr)) << 8; // pro Serverstart neu, sonst verwechselt der Client alte Sitzungen
        relay.SetUtteranceHandler([](uint16 channelId, uint8 userId, std::vector<int16_t>&& pcm)
        {
            Defer([channelId, userId, pcm = std::move(pcm)]() mutable { HandleUtterance(channelId, userId, std::move(pcm)); });
        });
        if (!relay.Start(cfg.bindAddress, cfg.port))
            return;
        transcriber.Start();
        relayActive = true;
        LOG_INFO("server.loading", "[VoiceChat] aktiv – UDP {}:{}, Clients sprechen an {}:{}", cfg.bindAddress, cfg.port, cfg.publicAddress, cfg.port);
        if (transcribeEnabled)
            LOG_INFO("server.loading", "[VoiceChat] Spracherkennung über {} ({})", cfg.whisperUrl, cfg.whisperLanguage);
    }

    void OnUpdate(uint32 diff) override
    {
        if (!relayActive)
            return;

        std::vector<std::function<void()>> pending;
        {
            std::lock_guard<std::mutex> guard(queueLock);
            pending.swap(deferred);
        }
        for (auto& fn : pending)
            fn();

        _timer += diff;
        if (_timer < 1000)
            return;
        _timer = 0;
        Sweep();
    }

    void OnShutdown() override
    {
        relayActive = false;
        relay.Stop();
        transcriber.Stop();
    }

private:
    uint32 _timer = 0;
};

class VoiceChatServer : public ServerScript
{
public:
    VoiceChatServer() : ServerScript("VoiceChatServer", {
        SERVERHOOK_CAN_PACKET_RECEIVE,
        SERVERHOOK_CAN_PACKET_SEND,
    }) {}

    // Voice-Opcodes übernimmt das Modul (im Welt-Thread), die Core-Handler sind nur Platzhalter
    bool CanPacketReceive(WorldSession* session, WorldPacket const& packet) override
    {
        if (!relayActive || !session || !IsVoiceOpcode(packet.GetOpcode()))
            return true;

        uint32 accountId = session->GetAccountId();
        Defer([accountId, copy = WorldPacket(packet)]() mutable { HandleClientPacket(accountId, copy); });
        return false;
    }

    // Der Core meldet "Voice-Chat aus" beim Einloggen – durch eine Kopie mit "an" ersetzen
    bool CanPacketSend(WorldSession* session, WorldPacket const& packet) override
    {
        if (!relayActive || !session || packet.GetOpcode() != SMSG_FEATURE_SYSTEM_STATUS || packet.size() < 2 || packet[1] != 0)
            return true;

        WorldPacket data(packet);
        data.put<uint8>(1, 1);
        session->SendPacket(&data);
        return false;
    }
};

class VoiceChatPlayer : public PlayerScript
{
public:
    VoiceChatPlayer() : PlayerScript("VoiceChatPlayer", {
        PLAYERHOOK_ON_LOGIN,
        PLAYERHOOK_ON_LOGOUT,
    }) {}

    void OnPlayerLogin(Player* player) override
    {
        if (!relayActive)
            return;
        ObjectGuid guid = player->GetGUID();
        Defer([guid]
        {
            if (Player* p = ObjectAccessor::FindConnectedPlayer(guid))
            {
                if (VoiceOf(p))
                    SendVoiceStatus(p->GetSession());
                JoinAvailable(p);
            }
        });
    }

    void OnPlayerLogout(Player* player) override
    {
        if (!relayActive)
            return;
        ObjectGuid guid = player->GetGUID();
        uint32 accountId = player->GetSession()->GetAccountId();
        Defer([guid, accountId]
        {
            RemoveFromAll(guid);
            auto itr = sessions.find(accountId);
            if (itr != sessions.end())
                itr->second.active = 0;
        });
    }
};

class VoiceChatGroup : public GroupScript
{
public:
    VoiceChatGroup() : GroupScript("VoiceChatGroup", {
        GROUPHOOK_ON_ADD_MEMBER,
        GROUPHOOK_ON_REMOVE_MEMBER,
        GROUPHOOK_ON_DISBAND,
    }) {}

    void OnAddMember(Group* /*group*/, ObjectGuid guid) override
    {
        if (!relayActive)
            return;
        Defer([guid]
        {
            if (Player* player = ObjectAccessor::FindConnectedPlayer(guid))
                JoinAvailable(player);
        });
    }

    void OnRemoveMember(Group* group, ObjectGuid guid, RemoveMethod /*method*/, ObjectGuid /*kicker*/, char const* /*reason*/) override
    {
        if (!relayActive)
            return;
        ObjectGuid groupGuid = group->GetGUID();
        Defer([groupGuid, guid]
        {
            if (VoiceChannel* ch = ChannelOf(groupGuid))
            {
                RemoveMember(*ch, guid);
                if (!HasSpeakers(*ch))
                    DeleteChannel(ch->id);
            }
        });
    }

    void OnDisband(Group* group) override
    {
        if (!relayActive)
            return;
        ObjectGuid groupGuid = group->GetGUID();
        Defer([groupGuid]
        {
            if (VoiceChannel* ch = ChannelOf(groupGuid))
                DeleteChannel(ch->id);
        });
    }
};

class VoiceChatCommands : public CommandScript
{
public:
    VoiceChatCommands() : CommandScript("VoiceChatCommands") {}

    ChatCommandTable GetCommands() const override
    {
        static ChatCommandTable voiceTable =
        {
            { "probe",    HandleProbe,    SEC_PLAYER,    Console::No },
            { "reencode", HandleReencode, SEC_GAMEMASTER, Console::Yes },
            { "praesenz", HandlePresence, SEC_GAMEMASTER, Console::Yes },
            { "umgebung", HandleProximity, SEC_GAMEMASTER, Console::Yes },
            { "",         HandleStatus,   SEC_PLAYER,    Console::Yes },
        };
        static ChatCommandTable commandTable =
        {
            { "voice", voiceTable },
        };
        return commandTable;
    }

    // .voice probe [halbtöne]: nächster Satz kommt mit geänderter Tonhöhe zurück (Stimme eines Bots der Gruppe)
    static bool HandleProbe(ChatHandler* handler, Optional<float> semitones)
    {
        Player* player = handler->GetPlayer();
        if (!relayActive || !player)
            return false;

        auto itr = sessions.find(player->GetSession()->GetAccountId());
        VoiceChannel* ch = itr != sessions.end() ? ChannelById(itr->second.active) : nullptr;
        Member* self = ch ? MemberOf(*ch, player->GetGUID()) : nullptr;
        if (!self)
        {
            handler->SendSysMessage("[VoiceChat] Erst den Sprachkanal der Gruppe aktivieren (Sprechblase am Chatfenster).");
            return true;
        }

        uint8 echoId = 0;
        for (auto const& [userId, m] : ch->members)
            if (m.listener)
            {
                echoId = userId;
                break;
            }
        if (!echoId)
            for (auto const& [userId, m] : ch->members)
                if (userId != self->userId)
                {
                    echoId = userId;
                    break;
                }
        if (!echoId)
        {
            handler->SendSysMessage("[VoiceChat] Für die Probe braucht der Kanal ein zweites Mitglied (z. B. einen Bot in der Gruppe).");
            return true;
        }

        float semis = std::clamp(semitones.value_or(-3.0f), -12.0f, 12.0f);
        relay.ArmProbe(ch->id, self->userId, echoId, semis);
        std::string echoName = "?";
        if (Player* echoPlayer = ObjectAccessor::FindConnectedPlayer(ch->members[echoId].guid))
            echoName = echoPlayer->GetName();
        handler->PSendSysMessage("[VoiceChat] Probe bereit ({:+.1f} Halbtöne): Sag einen Satz. Danach hörst du ihn mit der Stimme von {}.", semis, echoName);
        return true;
    }

    // .voice umgebung [an|aus]: Kanal „Umgebung“ (SW-34) zur Laufzeit schalten
    static bool HandleProximity(ChatHandler* handler, Optional<std::string> arg)
    {
        if (arg)
            cfg.proximity = (*arg == "an" || *arg == "on" || *arg == "1");
        // beim Umschalten die jeweils andere Art Kanal schließen, Sweep verteilt die Spieler neu
        std::vector<uint16> close;
        for (auto const& [id, ch] : channels)
            if ((ch.type == CHANNEL_CUSTOM) != cfg.proximity)
                close.push_back(id);
        for (uint16 id : close)
            DeleteChannel(id);
        uint32 members = 0;
        for (auto const& [id, ch] : channels)
            if (ch.type == CHANNEL_CUSTOM)
                members += ch.members.size();
        handler->PSendSysMessage("[VoiceChat] Kanal „{}“ {} ({} Plätze belegt)", cfg.proximityName, cfg.proximity ? "an" : "aus", members);
        return true;
    }

    // .voice praesenz <dB>: Mikrofon-Ausgleich beim Neu-Kodieren (0 = aus), gilt sofort
    static bool HandlePresence(ChatHandler* handler, float db)
    {
        reencodePresence = std::clamp(db, 0.0f, 15.0f);
        handler->PSendSysMessage("[VoiceChat] Präsenz +{:.0f} dB bei 2 kHz", reencodePresence.load());
        return true;
    }

    // .voice reencode [halbtöne|aus]: alle weitergeleiteten Stimmen neu kodieren (Test SW-34)
    static bool HandleReencode(ChatHandler* handler, Optional<std::string> arg)
    {
        if (arg && (*arg == "aus" || *arg == "off"))
            reencodeEnabled = false;
        else
        {
            reencodeEnabled = true;
            if (arg)
                reencodePitch = std::clamp(float(std::atof(arg->c_str())), -12.0f, 12.0f);
        }
        handler->PSendSysMessage("[VoiceChat] Neu kodieren {} ({:+.1f} Halbtöne)", reencodeEnabled ? "an" : "aus", reencodePitch.load());
        return true;
    }

    static bool HandleStatus(ChatHandler* handler)
    {
        if (!relayActive)
        {
            handler->SendSysMessage("[VoiceChat] aus (VoiceChat.Enable = 0 oder UDP-Port belegt).");
            return true;
        }

        uint32 voiced = 0, members = 0, listeners = 0;
        for (auto const& [id, ch] : channels)
            for (auto const& [userId, m] : ch.members)
            {
                if (m.listener)
                {
                    ++listeners;
                    continue;
                }
                ++members;
                if (m.Has(MEMBER_VOICED))
                    ++voiced;
            }

        // Adresse, die genau dieser Spieler im Roster bekommt (LAN oder öffentlich über den Tunnel)
        std::string address = cfg.publicAddress;
        if (Player* self = handler->GetSession() ? handler->GetSession()->GetPlayer() : nullptr)
            if (&RosterAddressFor(self) == &cfg.rosterAddressExternal)
                address = cfg.externalAddress;

        handler->SendSysMessage(Acore::StringFormat("[VoiceChat] UDP {}:{} | {} Kanäle, {} Mitglieder, {} sprechbereit, {} Bot-Zuhörer | UDP empfangen {} (Anmeldungen {}, verworfen {}), weitergeleitet {}",
            address, cfg.port, channels.size(), members, voiced, listeners, relay.Received(), relay.Registered(), relay.Rejected(), relay.Forwarded()));
        handler->PSendSysMessage("[VoiceChat] Präsenz +{:.0f} dB bei 2 kHz", reencodePresence.load());
        handler->PSendSysMessage("[VoiceChat] Neu kodieren {} ({:+.1f} Halbtöne) | neu kodiert {}, Echo-Pakete {}, Signatur falsch {}",
            reencodeEnabled ? "an" : "aus", reencodePitch.load(), relay.Reencoded(), relay.Echoed(), relay.BadSignature());
        handler->SendSysMessage(transcribeEnabled
            ? "[VoiceChat] Spracherkennung " + cfg.whisperUrl + ": " + transcriber.Status()
            : std::string("[VoiceChat] Spracherkennung aus (VoiceChat.Transcribe / WhisperUrl)"));

        Player* player = handler->GetSession() ? handler->GetSession()->GetPlayer() : nullptr;
        if (!player)
            return true;

        auto itr = sessions.find(player->GetSession()->GetAccountId());
        if (itr == sessions.end() || !itr->second.voice)
        {
            handler->SendSysMessage("Dein Client: Voice-Chat aus (Optionen > Sprachchat > aktivieren).");
            return true;
        }

        VoiceChannel* ch = ChannelById(itr->second.active);
        handler->PSendSysMessage("Dein Client: Voice an, Mikrofon {}, aktiver Kanal {}",
            itr->second.mic ? "an" : "aus", ch ? std::to_string(ch->id) : std::string("keiner"));
        return true;
    }
};

void Addmod_voicechatScripts()
{
    new VoiceChatWorld();
    new VoiceChatServer();
    new VoiceChatPlayer();
    new VoiceChatGroup();
    new VoiceChatCommands();
}
