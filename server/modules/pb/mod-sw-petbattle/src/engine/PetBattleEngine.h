/*
 * mod-sw-petbattle – Kampf-Engine.
 *
 * Ablauf einer Runde: beide Seiten wählen (Fähigkeit/Wechseln/Passen/Aufgeben), dann
 * Wechsel → Fähigkeiten nach Tempo (Vorrang zuerst) → Effekte über Zeit → Ablauf von Auren,
 * Wetter und Abklingzeiten → Tote ersetzen. Alles Zufällige kommt aus einem Generator mit
 * Startwert, damit der Simulator Kämpfe exakt wiederholen kann.
 */

#ifndef SW_PETBATTLE_ENGINE_H
#define SW_PETBATTLE_ENGINE_H

#include "PetBattleTypes.h"

#include <random>

namespace PetBattle
{
    enum class ActionType : uint8_t
    {
        None    = 0,
        Ability = 1, // value = Platz 0..2
        Swap    = 2, // value = Teamplatz 0..2
        Pass    = 3,
        Forfeit = 4,
        Trap    = 5, // Phase 2: wilde Haustiere fangen
    };

    struct Action
    {
        ActionType type = ActionType::None;
        uint8_t value = 0;
    };

    enum class EventType : uint8_t
    {
        RoundStart   = 1,  // value = Runde
        AbilityUsed  = 2,  // side/slot = Handelnder, id = Fähigkeit, target* = Ziel
        Damage       = 3,  // side/slot = Ziel, value = Schaden, flags = HitFlags, id = Fähigkeit/Aura
        Heal         = 4,
        Miss         = 5,  // side/slot = Ziel
        AuraApplied  = 6,  // side/slot = Träger, id = Aura, value = Restdauer
        AuraFaded    = 7,
        Death        = 8,
        Revive       = 9,  // value = neue Gesundheit
        Swap         = 10, // side = Team, slot = neues aktives Haustier
        Weather      = 11, // id = Wetter-Aura (0 = Ende), value = Dauer
        Stunned      = 12, // side/slot = betäubtes Haustier
        Blocked      = 13, // Angriff vollständig geblockt
        Absorbed     = 14, // value = absorbierter Schaden
        Passive      = 15, // id = Familie, deren Passiv auslöst
        BattleEnd    = 16, // value = Gewinnerseite (2 = unentschieden)
        Dodge        = 17,
    };

    enum HitFlags : uint8_t
    {
        HIT_CRIT   = 0x01,
        HIT_STRONG = 0x02,
        HIT_WEAK   = 0x04,
        HIT_TICK   = 0x08,
    };

    struct Event
    {
        EventType type = EventType::RoundStart;
        uint8_t side = 0;
        uint8_t slot = 0;
        int32_t value = 0;
        uint32_t id = 0;
        uint8_t flags = 0;
        uint8_t targetSide = 0;
        uint8_t targetSlot = 0;
    };

    struct AuraState
    {
        uint32_t auraId = 0;
        int16_t remaining = 0;   // 0 = dauerhaft (wenn Aura-Dauer 0)
        uint8_t stacks = 1;
        Family sourceFamily = FAMILY_NONE;
        int32_t sourcePower = 0;
        int32_t shieldLeft = 0;
        uint8_t blocksLeft = 0;
        uint8_t casterSide = 0;
    };

    struct PetState
    {
        PetSetup setup;
        Family family = FAMILY_CRITTER;
        int32_t maxHealth = 1;
        int32_t health = 1;
        int32_t power = 0;
        int32_t speed = 0;
        std::array<uint32_t, 3> abilities{};
        std::array<uint8_t, 3> cooldowns{};
        std::vector<AuraState> auras;
        uint8_t lockedSlot = 255;     // mehrrundige Fähigkeit läuft (Platz)
        uint8_t lockedTurn = 0;
        uint8_t undeadRounds = 0;     // Untot: kehrt für eine Runde zurück
        bool undeadUsed = false;
        bool mechanicalUsed = false;
        bool dragonkinBonus = false;  // Bonus in der nächsten Runde
        bool dragonkinPending = false;
        bool participated = false;
        uint8_t stunImmuneRounds = 0; // nach einer Betäubung kurz immun (Resilienz)
        uint32_t humanoidRound = 0;   // Runde, in der das Humanoid-Passiv schon geheilt hat

        bool Alive() const { return health > 0 || undeadRounds > 0; }
        bool HasAura(uint32_t id) const;
        AuraState* FindAura(uint32_t id);
    };

    struct TeamState
    {
        std::vector<PetState> pets;
        uint8_t active = 0;
        Action pending;
        bool hasPending = false;
        bool mustSwap = false;      // aktives Haustier tot, muss ersetzt werden

        PetState& Active() { return pets[active]; }
        PetState const& Active() const { return pets[active]; }
        bool AnyAlive() const;
        bool CanReplace() const; // gibt es außer dem aktiven ein Haustier mit Gesundheit?
    };

    enum class BattleState : uint8_t
    {
        WaitingForActions = 0,
        Finished          = 1,
    };

    class Battle
    {
    public:
        Battle(Library const& lib, TeamSetup const& team0, TeamSetup const& team1, uint32_t seed);

        BattleState State() const { return _state; }
        bool Finished() const { return _state == BattleState::Finished; }
        int Winner() const { return _winner; } // 0, 1 oder 2 (unentschieden)
        uint32_t Round() const { return _round; }
        uint32_t WeatherAura() const { return _weather.auraId; }
        int16_t WeatherRemaining() const { return _weather.remaining; }

        TeamState const& Team(uint8_t side) const { return _teams[side]; }
        Library const& Lib() const { return _lib; }

        // Muss diese Seite in dieser Phase etwas wählen?
        bool NeedsAction(uint8_t side) const;
        bool IsValid(uint8_t side, Action const& action) const;
        bool Submit(uint8_t side, Action const& action);
        bool ReadyToResolve() const;
        // Löst die Runde (oder die Ersatzphase) auf; Ereignisse danach in Events().
        void Resolve();
        std::vector<Event> const& Events() const { return _events; }
        void Forfeit(uint8_t side);

        // Hilfen für KI und Anzeige
        bool CanUseAbility(uint8_t side, uint8_t slot) const;
        bool CanSwapTo(uint8_t side, uint8_t idx) const;
        bool IsRooted(uint8_t side) const;
        int32_t EffectiveSpeed(PetState const& pet) const;
        float ExpectedDamage(uint8_t side, uint8_t slot) const;

    private:
        void InitPet(PetState& pet, PetSetup const& setup);
        void Emit(EventType type, uint8_t side, uint8_t slot, int32_t value = 0, uint32_t id = 0, uint8_t flags = 0,
                  uint8_t tSide = 0, uint8_t tSlot = 0);
        void DoSwap(uint8_t side, uint8_t idx);
        void DoAbility(uint8_t side, bool actedFirst);
        void ExecuteEffect(uint8_t side, AbilityDef const& ability, EffectDef const& eff, bool& turnHit, bool& turnRolled,
                           bool actedFirst, bool& stop);
        bool CheckCondition(uint8_t side, EffectDef const& eff, PetState const& target, bool actedFirst) const;
        bool RollHit(PetState const& attacker, PetState const& target, EffectDef const& eff);
        int32_t ScaledPoints(int32_t points, int32_t power) const;
        void DealDamage(uint8_t srcSide, uint8_t tgtSide, uint8_t tgtSlot, int32_t amount, Family family, uint32_t id,
                        uint8_t flags, bool canCrit, int32_t critBonus);
        void Heal(uint8_t side, uint8_t slot, int32_t amount, uint32_t id, uint8_t flags);
        void ApplyAura(uint8_t casterSide, uint8_t side, uint8_t slot, uint32_t auraId, uint8_t duration, Family family,
                       int32_t power);
        void RemoveAura(uint8_t side, uint8_t slot, size_t index);
        void SetWeather(uint32_t auraId, uint8_t duration, Family family, int32_t power);
        void HandleDeath(uint8_t side, uint8_t slot);
        void EndOfRound();
        void CheckEnd();
        int32_t AuraMod(PetState const& pet, int16_t AuraDef::*field) const;
        int32_t WeatherMod(int16_t AuraDef::*field) const;
        bool WeatherApplies(PetState const& pet) const;
        int Roll(int maxExclusive);

        Library const& _lib;
        std::array<TeamState, 2> _teams;
        AuraState _weather;
        BattleState _state = BattleState::WaitingForActions;
        int _winner = -1;
        uint32_t _round = 1;
        std::vector<Event> _events;
        std::mt19937 _rng;
        std::array<bool, 2> _actedThisRound{};
    };

    // Einfache KI für Trainer und wilde Haustiere.
    Action ChooseAction(Battle const& battle, uint8_t side, std::mt19937& rng);
}

#endif
