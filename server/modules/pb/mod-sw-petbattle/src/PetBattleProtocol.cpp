/*
 * mod-sw-petbattle – Addon-Protokoll (Präfix GPB, Felder mit ^, Listen mit ~ oder ,).
 */

#include "PetBattle.h"

#include "Chat.h"
#include "Player.h"
#include "StringFormat.h"
#include "WorldPacket.h"
#include "WorldSession.h"

#include <mutex>
#include <unordered_set>

namespace SwPetBattle
{
    namespace
    {
        std::mutex gAddonLock;
        std::unordered_set<ObjectGuid> gAddonPlayers;

        // auf höchstens n Bytes kürzen, ohne ein UTF-8-Zeichen zu zerschneiden
        std::string Truncate(std::string const& s, std::size_t n)
        {
            if (s.size() <= n)
                return s;
            std::size_t cut = n;
            while (cut > 0 && (static_cast<unsigned char>(s[cut]) & 0xC0) == 0x80)
                --cut;
            return s.substr(0, cut);
        }

        std::vector<std::string_view> Split(std::string_view s, char sep)
        {
            std::vector<std::string_view> out;
            std::size_t start = 0;
            while (true)
            {
                std::size_t const pos = s.find(sep, start);
                out.push_back(s.substr(start, pos == std::string_view::npos ? std::string_view::npos : pos - start));
                if (pos == std::string_view::npos)
                    break;
                start = pos + 1;
            }
            return out;
        }

        uint32 ToU32(std::string_view s)
        {
            uint32 v = 0;
            for (char c : s)
            {
                if (c < '0' || c > '9')
                    break;
                v = v * 10 + uint32(c - '0');
            }
            return v;
        }
    }

    namespace Proto
    {
        std::string Clean(std::string const& text)
        {
            std::string out;
            out.reserve(text.size());
            for (char c : text)
            {
                if (c == '^' || c == '~' || c == '|' || c == '\t' || c == '\n' || c == '\r')
                    out += ' ';
                else
                    out += c;
            }
            return out;
        }

        void Send(Player* player, std::string const& payload)
        {
            if (!player || !player->GetSession() || IsBot(player))
                return;
            std::string const full = std::string(PREFIX) + "\t" + Truncate(payload, MAX_PAYLOAD);
            WorldPacket data;
            ChatHandler::BuildChatPacket(data, CHAT_MSG_WHISPER, LANG_ADDON, player, player, full);
            player->GetSession()->SendPacket(&data);
        }

        bool HasAddon(Player* player)
        {
            std::lock_guard<std::mutex> guard(gAddonLock);
            return player && gAddonPlayers.count(player->GetGUID());
        }

        void ForgetAddon(Player* player)
        {
            std::lock_guard<std::mutex> guard(gAddonLock);
            gAddonPlayers.erase(player->GetGUID());
        }

        void SendDefinitions(Player* player)
        {
            DataPtr data = GetData();
            for (uint8 f = 0; f < PetBattle::FAMILY_COUNT; ++f)
                Send(player, Acore::StringFormat("F^{}^{}^{}^{}^{}", f, data->familyNames[f], data->lib.strong[f],
                                                 data->lib.weak[f], data->familyPassives[f]));
            for (auto const& [id, a] : data->abilities)
            {
                Send(player, Acore::StringFormat("A^{}^{}^{}^{}^{}^{}^{}^{}", id, a.name, a.family, a.cooldown,
                                                 a.priority ? 1 : 0, a.visualSpell, a.values, a.tickValues));
                Send(player, Acore::StringFormat("AD^{}^{}", id, a.description));
            }
            for (auto const& [id, a] : data->auras)
                Send(player, Acore::StringFormat("N^{}^{}^{}^{}", id, a.name, a.iconSpell, a.description));
            Send(player, Acore::StringFormat("DE^{}", data->version));
        }

        void SendJournal(Player* player)
        {
            Collection* c = Pets::Get(player);
            if (!c)
                return;
            DataPtr data = GetData();
            Send(player, Acore::StringFormat("J^{}", c->pets.size()));
            for (OwnedPet const& p : c->pets)
            {
                auto sp = data->species.find(p.species);
                PetBattle::SpeciesDef const* def = data->lib.Species(p.species);
                if (sp == data->species.end() || !def)
                    continue;
                PetBattle::Stats const st = PetBattle::ComputeStats(*def, data->lib.Breed(p.breed), p.level, p.quality);
                auto bn = data->breedNames.find(p.breed);
                std::string abilities;
                for (uint8 i = 0; i < 6; ++i)
                    abilities += (i ? "~" : "") + std::to_string(def->abilities[i]);
                Send(player, Acore::StringFormat("Q^{}^{}^{}^{}^{}^{}^{}^{}^{}^{}^{}^{}^{}^{}^{}^{}", p.id, p.species,
                                                 Pets::DisplayName(p, *data), sp->second.family, p.level, p.xp,
                                                 p.level >= PetBattle::PET_MAX_LEVEL ? 0 : Pets::XpForLevel(p.level), p.quality,
                                                 bn == data->breedNames.end() ? "" : bn->second, st.health, st.power,
                                                 st.speed, p.choice, sp->second.companionSpell, sp->second.creatureEntry,
                                                 abilities));
            }
            Send(player, Acore::StringFormat("T^{}^{}^{}", c->team[0], c->team[1], c->team[2]));
            Send(player, "JE");
        }

        void Dispatch(Player* player, std::string_view msg)
        {
            std::vector<std::string_view> f = Split(msg, '^');
            std::string_view const cmd = f[0];
            auto arg = [&](std::size_t i) { return i < f.size() ? ToU32(f[i]) : 0u; };

            if (cmd == "HELLO")
            {
                {
                    std::lock_guard<std::mutex> guard(gAddonLock);
                    gAddonPlayers.insert(player->GetGUID());
                }
                DataPtr data = GetData();
                bool const inBattle = Battles::IsInBattle(player);
                Send(player, Acore::StringFormat("OK^{}^{}^{}", PROTOCOL_VERSION, data->version, inBattle ? 1 : 0));
                if (arg(2) != data->version)
                    SendDefinitions(player);
                SendJournal(player);
                if (inBattle)
                    Battles::SendSync(player);
            }
            else if (cmd == "DEFS")
                SendDefinitions(player);
            else if (cmd == "J")
                SendJournal(player);
            else if (cmd == "TEAM")
            {
                std::string error;
                if (!Pets::SetTeamSlot(player, uint8(arg(1)), arg(2), &error) && !error.empty())
                    Send(player, "ERR^" + error);
                SendJournal(player);
            }
            else if (cmd == "CHOICE")
            {
                Pets::SetChoice(player, arg(1), uint8(arg(2)));
                SendJournal(player);
            }
            else if (cmd == "ACT")
            {
                PetBattle::Action action;
                action.type = PetBattle::ActionType(arg(2));
                action.value = uint8(arg(3));
                Battles::SubmitInput(player, action, arg(1));
            }
            else if (cmd == "FF")
                Battles::Forfeit(player);
            else if (cmd == "SYNC")
                Battles::SendSync(player);
        }
    }
}
