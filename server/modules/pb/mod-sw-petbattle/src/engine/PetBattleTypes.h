/*
 * mod-sw-petbattle – Kampf-Engine, Datentypen.
 *
 * Die Engine kennt weder Spieler noch Kreaturen noch Datenbank: Sie bekommt zwei Teams und eine
 * Bibliothek mit Fähigkeiten/Auren/Arten und rechnet Runden aus. Dadurch läuft sie unverändert im
 * Worldserver und im Simulator (macos/tools/petbattle_sim).
 */

#ifndef SW_PETBATTLE_TYPES_H
#define SW_PETBATTLE_TYPES_H

#include <array>
#include <cstdint>
#include <string>
#include <unordered_map>
#include <vector>

namespace PetBattle
{
    enum Family : uint8_t
    {
        FAMILY_HUMANOID   = 0,
        FAMILY_DRAGONKIN  = 1,
        FAMILY_FLYING     = 2,
        FAMILY_UNDEAD     = 3,
        FAMILY_CRITTER    = 4,
        FAMILY_MAGIC      = 5,
        FAMILY_ELEMENTAL  = 6,
        FAMILY_BEAST      = 7,
        FAMILY_AQUATIC    = 8,
        FAMILY_MECHANICAL = 9,
        FAMILY_COUNT      = 10,
        FAMILY_NONE       = 255,
    };

    enum class EffectType : uint8_t
    {
        None         = 0,
        Damage       = 1,  // points × (1 + Kraft/20)
        DamagePct    = 2,  // points % der max. Gesundheit des Ziels
        Heal         = 3,  // points × (1 + Kraft/20)
        HealPct      = 4,  // points % der eigenen max. Gesundheit
        ApplyAura    = 5,  // aura, Dauer aus der Aura (oder param)
        RemoveAuras  = 6,  // entfernt alle Auren des Ziels (Reinigen)
        SetWeather   = 7,  // aura = Wetter-Aura
        SelfDamagePct= 8,  // points % der eigenen max. Gesundheit
        SwapEnemy    = 9,  // tauscht das gegnerische Haustier gegen ein zufälliges lebendes
        DamageExecute= 10, // wie Damage, ×2 wenn Ziel unter cond_value % (Standard 25)
    };

    enum class Target : uint8_t
    {
        Enemy     = 0,
        Self      = 1,
        EnemyTeam = 2, // alle lebenden Gegner
        OwnTeam   = 3, // alle eigenen lebenden Haustiere
    };

    enum class Condition : uint8_t
    {
        None           = 0,
        TargetHpBelow  = 1, // Ziel unter value %
        TargetHpAbove  = 2,
        SelfHpBelow    = 3,
        TargetHasAura  = 4, // value = Aura-ID
        SelfHasAura    = 5,
        WeatherIs      = 6, // value = Wetter-Aura-ID
        ActedFirst     = 7, // eigenes Haustier hat in dieser Runde zuerst gehandelt
        ActedLast      = 8,
        TargetFamily   = 9, // value = Familie
    };

    enum EffectFlags : uint8_t
    {
        EFFECT_OWN_HIT_ROLL     = 0x01, // würfelt eigenen Treffer statt den der Runde zu übernehmen
        EFFECT_HITS_UNTARGETABLE= 0x02, // trifft auch fliegende/eingegrabene Ziele
        EFFECT_NO_CRIT          = 0x04,
        EFFECT_STOP_ON_MISS     = 0x08, // Fähigkeit endet in dieser Runde, wenn dieser Effekt verfehlt
    };

    enum AuraFlags : uint32_t
    {
        AURA_STUN          = 0x0001, // Haustier kann nicht handeln
        AURA_UNTARGETABLE  = 0x0002, // fliegt/eingegraben: Angriffe verfehlen
        AURA_ROOT          = 0x0004, // kann nicht gewechselt werden
        AURA_WEATHER       = 0x0008, // Wetter (liegt auf dem Schlachtfeld)
        AURA_DEBUFF        = 0x0010, // schädlich (für KI/Anzeige)
        AURA_KEEP_ON_SWAP  = 0x0020, // bleibt beim Auswechseln bestehen
    };

    enum class TickType : uint8_t
    {
        None      = 0,
        Damage    = 1,
        Heal      = 2,
        DamagePct = 3,
        HealPct   = 4,
    };

    struct EffectDef
    {
        EffectType type = EffectType::None;
        Target target = Target::Enemy;
        int32_t points = 0;
        uint8_t accuracy = 100;       // Trefferchance in %
        uint8_t chance = 100;         // Wahrscheinlichkeit, dass der Effekt überhaupt eintritt
        uint32_t auraId = 0;
        uint8_t duration = 0;         // 0 = Dauer der Aura
        Condition cond = Condition::None;
        int32_t condValue = 0;
        uint8_t hits = 1;             // Mehrfachtreffer
        uint8_t flags = 0;
    };

    struct AbilityDef
    {
        uint32_t id = 0;
        Family family = FAMILY_HUMANOID;
        uint8_t cooldown = 0;         // Runden
        bool priority = false;        // handelt immer zuerst
        std::vector<std::vector<EffectDef>> turns; // eine Liste pro Runde der Fähigkeit
    };

    struct AuraDef
    {
        uint32_t id = 0;
        uint8_t duration = 1;         // Runden, 0 = dauerhaft
        uint8_t maxStacks = 1;
        uint32_t flags = 0;
        int16_t modDamageDone = 0;    // %
        int16_t modDamageTaken = 0;   // %
        int16_t modHealingTaken = 0;  // %
        int16_t modSpeed = 0;         // %
        int16_t modAccuracy = 0;      // Prozentpunkte
        int16_t modDodge = 0;         // Prozentpunkte
        int16_t modCrit = 0;          // Prozentpunkte
        TickType tick = TickType::None;
        int32_t tickPoints = 0;
        uint8_t blockCount = 0;       // blockt so viele Angriffe vollständig
        int32_t shieldPoints = 0;     // absorbiert so viel Schaden (× 1 + Kraft/20 des Wirkers)
        Family weatherFamily = FAMILY_NONE; // Wetter: Fähigkeiten dieser Familie …
        int16_t weatherPct = 0;             // … verursachen so viel % mehr Schaden
        int32_t expireDamage = 0;     // Schaden beim Ablaufen (z. B. Bombe), × 1 + Kraft/20
    };

    struct SpeciesDef
    {
        uint32_t id = 0;
        Family family = FAMILY_CRITTER;
        float baseHealth = 8.0f;
        float basePower = 8.0f;
        float baseSpeed = 8.0f;
        std::array<uint32_t, 6> abilities{}; // Platz 1a, 2a, 3a, 1b, 2b, 3b
    };

    struct BreedDef
    {
        uint8_t id = 0;
        float health = 0.0f;
        float power = 0.0f;
        float speed = 0.0f;
    };

    struct Library
    {
        std::unordered_map<uint32_t, AbilityDef> abilities;
        std::unordered_map<uint32_t, AuraDef> auras;
        std::unordered_map<uint32_t, SpeciesDef> species;
        std::unordered_map<uint8_t, BreedDef> breeds;
        // strong[a] = Familie, gegen die Fähigkeiten der Familie a ×1,5 machen; weak[a] = ×0,67
        std::array<uint8_t, FAMILY_COUNT> strong{};
        std::array<uint8_t, FAMILY_COUNT> weak{};

        AbilityDef const* Ability(uint32_t id) const;
        AuraDef const* Aura(uint32_t id) const;
        SpeciesDef const* Species(uint32_t id) const;
        BreedDef const* Breed(uint8_t id) const;
        void SetDefaultFamilyMatrix();
        float FamilyModifier(Family abilityFamily, Family targetFamily) const;
    };

    // Freischaltstufen der sechs Fähigkeiten (Reihenfolge wie SpeciesDef::abilities)
    constexpr std::array<uint8_t, 6> ABILITY_UNLOCK_LEVEL = { 1, 2, 4, 10, 15, 20 };
    constexpr uint8_t PET_MAX_LEVEL = 25;
    constexpr uint8_t TEAM_SIZE = 3;

    struct Stats
    {
        int32_t health = 0;
        int32_t power = 0;
        int32_t speed = 0;
    };

    // Qualität 0 = Schlecht, 1 = Gewöhnlich, 2 = Selten, 3 = Episch, 4 = Legendär
    float QualityMultiplier(uint8_t quality);
    Stats ComputeStats(SpeciesDef const& species, BreedDef const* breed, uint8_t level, uint8_t quality);
    // Aktive Fähigkeiten aus der Wahl (Bit i = Platz i nutzt Variante b), beachtet Freischaltstufen.
    std::array<uint32_t, 3> ActiveAbilities(SpeciesDef const& species, uint8_t level, uint8_t choiceBits);

    struct PetSetup
    {
        uint64_t externalId = 0;      // Haustier-ID aus der Datenbank (0 = NPC)
        uint32_t speciesId = 0;
        uint8_t level = 1;
        uint8_t quality = 1;
        uint8_t breed = 0;
        uint8_t choiceBits = 0;
        int32_t health = -1;          // aktuelle Gesundheit, -1 = voll
    };

    using TeamSetup = std::vector<PetSetup>;
}

#endif
