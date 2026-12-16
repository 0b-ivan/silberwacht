/*
 * mod-sw-petbattle – Kampf-Engine (siehe PetBattleEngine.h).
 */

#include "PetBattleEngine.h"

#include <algorithm>
#include <cmath>

namespace PetBattle
{
    // ---- Bibliothek ----------------------------------------------------------------------------

    AbilityDef const* Library::Ability(uint32_t id) const
    {
        auto it = abilities.find(id);
        return it == abilities.end() ? nullptr : &it->second;
    }

    AuraDef const* Library::Aura(uint32_t id) const
    {
        auto it = auras.find(id);
        return it == auras.end() ? nullptr : &it->second;
    }

    SpeciesDef const* Library::Species(uint32_t id) const
    {
        auto it = species.find(id);
        return it == species.end() ? nullptr : &it->second;
    }

    BreedDef const* Library::Breed(uint8_t id) const
    {
        auto it = breeds.find(id);
        return it == breeds.end() ? nullptr : &it->second;
    }

    void Library::SetDefaultFamilyMatrix()
    {
        // Fähigkeiten der Familie a sind stark gegen strong[a] und schwach gegen weak[a].
        strong = { FAMILY_DRAGONKIN, FAMILY_MAGIC, FAMILY_AQUATIC, FAMILY_HUMANOID, FAMILY_UNDEAD,
                   FAMILY_FLYING, FAMILY_MECHANICAL, FAMILY_CRITTER, FAMILY_ELEMENTAL, FAMILY_BEAST };
        weak   = { FAMILY_BEAST, FAMILY_UNDEAD, FAMILY_DRAGONKIN, FAMILY_AQUATIC, FAMILY_HUMANOID,
                   FAMILY_MECHANICAL, FAMILY_CRITTER, FAMILY_FLYING, FAMILY_MAGIC, FAMILY_ELEMENTAL };
    }

    float Library::FamilyModifier(Family abilityFamily, Family targetFamily) const
    {
        if (abilityFamily >= FAMILY_COUNT || targetFamily >= FAMILY_COUNT)
            return 1.0f;
        if (strong[abilityFamily] == targetFamily)
            return 1.5f;
        if (weak[abilityFamily] == targetFamily)
            return 2.0f / 3.0f;
        return 1.0f;
    }

    float QualityMultiplier(uint8_t quality)
    {
        static constexpr float MULT[] = { 1.0f, 1.1f, 1.2f, 1.3f, 1.4f };
        return MULT[std::min<uint8_t>(quality, 4)];
    }

    Stats ComputeStats(SpeciesDef const& species, BreedDef const* breed, uint8_t level, uint8_t quality)
    {
        float const q = QualityMultiplier(quality);
        float const lvl = std::clamp<float>(level, 1, PET_MAX_LEVEL);
        float const h = species.baseHealth + (breed ? breed->health : 0.0f);
        float const p = species.basePower + (breed ? breed->power : 0.0f);
        float const s = species.baseSpeed + (breed ? breed->speed : 0.0f);
        Stats st;
        st.health = int32_t(std::lround(100.0f + h * 5.0f * lvl * q));
        st.power = std::max<int32_t>(1, int32_t(std::lround(p * lvl * q)));
        st.speed = std::max<int32_t>(1, int32_t(std::lround(s * lvl * q)));
        return st;
    }

    std::array<uint32_t, 3> ActiveAbilities(SpeciesDef const& species, uint8_t level, uint8_t choiceBits)
    {
        std::array<uint32_t, 3> out{};
        for (uint8_t i = 0; i < 3; ++i)
        {
            bool const wantB = (choiceBits >> i) & 1;
            bool const bOpen = species.abilities[i + 3] && level >= ABILITY_UNLOCK_LEVEL[i + 3];
            bool const aOpen = species.abilities[i] && level >= ABILITY_UNLOCK_LEVEL[i];
            if (wantB && bOpen)
                out[i] = species.abilities[i + 3];
            else if (aOpen)
                out[i] = species.abilities[i];
            else if (bOpen)
                out[i] = species.abilities[i + 3];
        }
        return out;
    }

    // ---- Zustände ------------------------------------------------------------------------------

    bool PetState::HasAura(uint32_t id) const
    {
        return std::any_of(auras.begin(), auras.end(), [id](AuraState const& a) { return a.auraId == id; });
    }

    AuraState* PetState::FindAura(uint32_t id)
    {
        for (AuraState& a : auras)
            if (a.auraId == id)
                return &a;
        return nullptr;
    }

    bool TeamState::AnyAlive() const
    {
        return std::any_of(pets.begin(), pets.end(), [](PetState const& p) { return p.Alive(); });
    }

    bool TeamState::CanReplace() const
    {
        for (uint8_t i = 0; i < pets.size(); ++i)
            if (i != active && pets[i].health > 0)
                return true;
        return false;
    }

    // ---- Kampf ---------------------------------------------------------------------------------

    Battle::Battle(Library const& lib, TeamSetup const& team0, TeamSetup const& team1, uint32_t seed)
        : _lib(lib), _rng(seed)
    {
        TeamSetup const* setups[2] = { &team0, &team1 };
        for (uint8_t side = 0; side < 2; ++side)
        {
            for (PetSetup const& setup : *setups[side])
            {
                if (_teams[side].pets.size() >= TEAM_SIZE || !_lib.Species(setup.speciesId))
                    continue;
                PetState pet;
                InitPet(pet, setup);
                _teams[side].pets.push_back(pet);
            }
            // erstes lebendes Haustier beginnt
            for (uint8_t i = 0; i < _teams[side].pets.size(); ++i)
                if (_teams[side].pets[i].Alive())
                {
                    _teams[side].active = i;
                    break;
                }
            if (!_teams[side].pets.empty())
                _teams[side].Active().participated = true;
        }
        CheckEnd();
    }

    void Battle::InitPet(PetState& pet, PetSetup const& setup)
    {
        SpeciesDef const& species = *_lib.Species(setup.speciesId);
        Stats const st = ComputeStats(species, _lib.Breed(setup.breed), setup.level, setup.quality);
        pet.setup = setup;
        pet.family = species.family;
        pet.maxHealth = st.health;
        pet.health = setup.health < 0 ? st.health : std::min(setup.health, st.health);
        pet.power = st.power;
        pet.speed = st.speed;
        pet.abilities = ActiveAbilities(species, setup.level, setup.choiceBits);
    }

    int Battle::Roll(int maxExclusive)
    {
        if (maxExclusive <= 1)
            return 0;
        return std::uniform_int_distribution<int>(0, maxExclusive - 1)(_rng);
    }

    void Battle::Emit(EventType type, uint8_t side, uint8_t slot, int32_t value, uint32_t id, uint8_t flags,
                      uint8_t tSide, uint8_t tSlot)
    {
        Event e;
        e.type = type;
        e.side = side;
        e.slot = slot;
        e.value = value;
        e.id = id;
        e.flags = flags;
        e.targetSide = tSide;
        e.targetSlot = tSlot;
        _events.push_back(e);
    }

    bool Battle::NeedsAction(uint8_t side) const
    {
        if (Finished() || side > 1)
            return false;
        TeamState const& team = _teams[side];
        if (_teams[0].mustSwap || _teams[1].mustSwap)
            return team.mustSwap && !team.hasPending;
        if (team.hasPending)
            return false;
        // mehrrundige Fähigkeit läuft weiter, ohne dass gewählt wird
        return team.Active().lockedSlot == 255;
    }

    bool Battle::ReadyToResolve() const
    {
        return !Finished() && !NeedsAction(0) && !NeedsAction(1);
    }

    bool Battle::CanUseAbility(uint8_t side, uint8_t slot) const
    {
        if (side > 1 || slot > 2)
            return false;
        PetState const& pet = _teams[side].Active();
        return pet.Alive() && pet.abilities[slot] && _lib.Ability(pet.abilities[slot]) && pet.cooldowns[slot] == 0 &&
               pet.lockedSlot == 255;
    }

    bool Battle::CanSwapTo(uint8_t side, uint8_t idx) const
    {
        if (side > 1)
            return false;
        TeamState const& team = _teams[side];
        return idx < team.pets.size() && idx != team.active && team.pets[idx].health > 0;
    }

    bool Battle::IsRooted(uint8_t side) const
    {
        PetState const& pet = _teams[side].Active();
        for (AuraState const& a : pet.auras)
            if (AuraDef const* def = _lib.Aura(a.auraId))
                if (def->flags & AURA_ROOT)
                    return true;
        return false;
    }

    bool Battle::IsValid(uint8_t side, Action const& action) const
    {
        if (Finished() || side > 1)
            return false;
        if (action.type == ActionType::Forfeit)
            return true;
        TeamState const& team = _teams[side];
        if (_teams[0].mustSwap || _teams[1].mustSwap)
            return team.mustSwap && action.type == ActionType::Swap && CanSwapTo(side, action.value);
        if (team.Active().lockedSlot != 255)
            return false;
        switch (action.type)
        {
            case ActionType::Ability: return CanUseAbility(side, action.value);
            case ActionType::Swap:    return !IsRooted(side) && CanSwapTo(side, action.value);
            case ActionType::Pass:    return true;
            default:                  return false;
        }
    }

    bool Battle::Submit(uint8_t side, Action const& action)
    {
        if (!IsValid(side, action))
            return false;
        _teams[side].pending = action;
        _teams[side].hasPending = true;
        return true;
    }

    void Battle::Forfeit(uint8_t side)
    {
        if (Finished())
            return;
        _events.clear();
        _winner = side == 0 ? 1 : 0;
        _state = BattleState::Finished;
        Emit(EventType::BattleEnd, 0, 0, _winner);
    }

    void Battle::Resolve()
    {
        _events.clear();
        if (Finished())
            return;

        for (uint8_t side = 0; side < 2; ++side)
            if (_teams[side].hasPending && _teams[side].pending.type == ActionType::Forfeit)
            {
                Forfeit(side);
                return;
            }

        // Ersatzphase: tote aktive Haustiere werden ersetzt, keine neue Runde
        if (_teams[0].mustSwap || _teams[1].mustSwap)
        {
            for (uint8_t side = 0; side < 2; ++side)
            {
                TeamState& team = _teams[side];
                if (team.mustSwap && team.hasPending && team.pending.type == ActionType::Swap)
                {
                    DoSwap(side, team.pending.value);
                    team.mustSwap = false;
                }
                team.hasPending = false;
            }
            return;
        }

        Emit(EventType::RoundStart, 0, 0, int32_t(_round));
        _actedThisRound = { false, false };

        // laufende mehrrundige Fähigkeiten
        for (uint8_t side = 0; side < 2; ++side)
        {
            TeamState& team = _teams[side];
            if (team.Active().lockedSlot != 255)
            {
                team.pending = { ActionType::Ability, team.Active().lockedSlot };
                team.hasPending = true;
            }
        }

        // 1. Wechsel (wer wechselt oder passt, hat für diese Runde schon gehandelt)
        for (uint8_t side = 0; side < 2; ++side)
        {
            if (!_teams[side].hasPending || _teams[side].pending.type != ActionType::Ability)
                _actedThisRound[side] = true;
            if (_teams[side].hasPending && _teams[side].pending.type == ActionType::Swap)
                DoSwap(side, _teams[side].pending.value);
        }

        // 2. Fähigkeiten: Vorrang, dann Tempo, bei Gleichstand Zufall
        std::vector<uint8_t> order;
        for (uint8_t side = 0; side < 2; ++side)
            if (_teams[side].hasPending && _teams[side].pending.type == ActionType::Ability)
                order.push_back(side);
        if (order.size() == 2)
        {
            auto prio = [this](uint8_t side) {
                PetState const& pet = _teams[side].Active();
                uint8_t const slot = _teams[side].pending.value;
                AbilityDef const* ab = slot < 3 ? _lib.Ability(pet.abilities[slot]) : nullptr;
                return ab && ab->priority && pet.lockedSlot == 255;
            };
            bool const p0 = prio(0), p1 = prio(1);
            bool swapOrder = false;
            if (p0 != p1)
                swapOrder = p1;
            else
            {
                int32_t const s0 = EffectiveSpeed(_teams[0].Active());
                int32_t const s1 = EffectiveSpeed(_teams[1].Active());
                swapOrder = s1 > s0 || (s1 == s0 && Roll(2) == 1);
            }
            if (swapOrder)
                std::swap(order[0], order[1]);
        }
        for (size_t i = 0; i < order.size(); ++i)
            DoAbility(order[i], i == 0);

        // 3. Rundenende
        EndOfRound();

        for (uint8_t side = 0; side < 2; ++side)
        {
            TeamState& team = _teams[side];
            team.hasPending = false;
            team.mustSwap = !team.Active().Alive() && team.CanReplace();
        }
        CheckEnd();
        if (!Finished())
        {
            ++_round;
            if (_round > 100)
            {
                _winner = 2;
                _state = BattleState::Finished;
                Emit(EventType::BattleEnd, 0, 0, 2);
            }
        }
    }

    void Battle::CheckEnd()
    {
        if (Finished())
            return;
        bool const a0 = _teams[0].AnyAlive();
        bool const a1 = _teams[1].AnyAlive();
        if (a0 && a1)
            return;
        _winner = (!a0 && !a1) ? 2 : (a0 ? 0 : 1);
        _state = BattleState::Finished;
        Emit(EventType::BattleEnd, 0, 0, _winner);
    }

    void Battle::DoSwap(uint8_t side, uint8_t idx)
    {
        TeamState& team = _teams[side];
        if (idx >= team.pets.size() || idx == team.active)
            return;
        PetState& old = team.Active();
        old.lockedSlot = 255;
        for (size_t i = old.auras.size(); i-- > 0;)
        {
            AuraDef const* def = _lib.Aura(old.auras[i].auraId);
            if (!def || !(def->flags & AURA_KEEP_ON_SWAP))
                RemoveAura(side, team.active, i);
        }
        team.active = idx;
        team.Active().participated = true;
        Emit(EventType::Swap, side, idx);
    }

    int32_t Battle::AuraMod(PetState const& pet, int16_t AuraDef::*field) const
    {
        int32_t sum = 0;
        for (AuraState const& a : pet.auras)
            if (AuraDef const* def = _lib.Aura(a.auraId))
                sum += int32_t(def->*field) * a.stacks;
        return sum;
    }

    bool Battle::WeatherApplies(PetState const& pet) const
    {
        return _weather.auraId && pet.family != FAMILY_ELEMENTAL;
    }

    int32_t Battle::WeatherMod(int16_t AuraDef::*field) const
    {
        if (!_weather.auraId)
            return 0;
        AuraDef const* def = _lib.Aura(_weather.auraId);
        return def ? int32_t(def->*field) : 0;
    }

    int32_t Battle::EffectiveSpeed(PetState const& pet) const
    {
        int32_t pct = 100 + AuraMod(pet, &AuraDef::modSpeed);
        if (WeatherApplies(pet))
            pct += WeatherMod(&AuraDef::modSpeed);
        float speed = float(pet.speed) * std::max(0, pct) / 100.0f;
        if (pet.family == FAMILY_FLYING && pet.health * 2 > pet.maxHealth)
            speed *= 1.5f;
        return int32_t(speed);
    }

    int32_t Battle::ScaledPoints(int32_t points, int32_t power) const
    {
        return int32_t(std::lround(points * (1.0f + power / 20.0f)));
    }

    void Battle::DoAbility(uint8_t side, bool actedFirst)
    {
        TeamState& team = _teams[side];
        PetState& pet = team.Active();
        if (!pet.Alive())
            return;
        bool const locked = pet.lockedSlot != 255;
        uint8_t const slot = locked ? pet.lockedSlot : team.pending.value;
        if (slot > 2)
            return;
        AbilityDef const* ability = _lib.Ability(pet.abilities[slot]);
        if (!ability)
            return;

        for (AuraState const& a : pet.auras)
            if (AuraDef const* def = _lib.Aura(a.auraId))
                if (def->flags & AURA_STUN)
                {
                    Emit(EventType::Stunned, side, team.active);
                    pet.lockedSlot = 255;
                    return;
                }

        uint8_t const turn = locked ? pet.lockedTurn : 0;
        if (turn == 0 && ability->cooldown)
            pet.cooldowns[slot] = ability->cooldown + 1; // läuft am Ende dieser Runde schon um eins herunter

        uint8_t const enemySide = side ^ 1;
        Emit(EventType::AbilityUsed, side, team.active, int32_t(turn), ability->id, 0, enemySide, _teams[enemySide].active);
        _actedThisRound[side] = true;
        pet.participated = true;

        if (turn < ability->turns.size())
        {
            bool turnHit = false, turnRolled = false, stop = false;
            for (EffectDef const& eff : ability->turns[turn])
            {
                ExecuteEffect(side, *ability, eff, turnHit, turnRolled, actedFirst, stop);
                if (stop || !team.Active().Alive())
                    break;
            }
        }

        PetState& now = team.Active();
        if (&now == &pet && pet.Alive() && ability->turns.size() > 1 && turn + 1u < ability->turns.size())
        {
            pet.lockedSlot = slot;
            pet.lockedTurn = uint8_t(turn + 1);
        }
        else
        {
            pet.lockedSlot = 255;
            pet.lockedTurn = 0;
        }
    }

    bool Battle::CheckCondition(uint8_t side, EffectDef const& eff, PetState const& target, bool actedFirst) const
    {
        PetState const& self = _teams[side].Active();
        auto pct = [](PetState const& p) { return p.maxHealth ? p.health * 100 / p.maxHealth : 0; };
        switch (eff.cond)
        {
            case Condition::None:          return true;
            case Condition::TargetHpBelow: return pct(target) < eff.condValue;
            case Condition::TargetHpAbove: return pct(target) > eff.condValue;
            case Condition::SelfHpBelow:   return pct(self) < eff.condValue;
            case Condition::TargetHasAura: return target.HasAura(uint32_t(eff.condValue));
            case Condition::SelfHasAura:   return self.HasAura(uint32_t(eff.condValue));
            case Condition::WeatherIs:     return _weather.auraId == uint32_t(eff.condValue);
            case Condition::ActedFirst:    return actedFirst;
            case Condition::ActedLast:     return !actedFirst;
            case Condition::TargetFamily:  return target.family == Family(eff.condValue);
        }
        return true;
    }

    bool Battle::RollHit(PetState const& attacker, PetState const& target, EffectDef const& eff)
    {
        for (AuraState const& a : target.auras)
            if (AuraDef const* def = _lib.Aura(a.auraId))
                if ((def->flags & AURA_UNTARGETABLE) && !(eff.flags & EFFECT_HITS_UNTARGETABLE))
                    return false;
        int32_t chance = eff.accuracy + AuraMod(attacker, &AuraDef::modAccuracy) - AuraMod(target, &AuraDef::modDodge);
        if (WeatherApplies(attacker))
            chance += WeatherMod(&AuraDef::modAccuracy);
        chance = std::clamp(chance, 0, 100);
        return Roll(100) < chance;
    }

    void Battle::ExecuteEffect(uint8_t side, AbilityDef const& ability, EffectDef const& eff, bool& turnHit,
                               bool& turnRolled, bool actedFirst, bool& stop)
    {
        if (eff.chance < 100 && Roll(100) >= eff.chance)
            return;

        TeamState& own = _teams[side];
        uint8_t const enemySide = side ^ 1;
        TeamState& enemy = _teams[enemySide];
        PetState& self = own.Active();

        // Ziele sammeln
        std::vector<std::pair<uint8_t, uint8_t>> targets;
        switch (eff.target)
        {
            case Target::Enemy:
                if (enemy.Active().Alive())
                    targets.emplace_back(enemySide, enemy.active);
                break;
            case Target::Self:
                targets.emplace_back(side, own.active);
                break;
            case Target::EnemyTeam:
                for (uint8_t i = 0; i < enemy.pets.size(); ++i)
                    if (enemy.pets[i].Alive())
                        targets.emplace_back(enemySide, i);
                break;
            case Target::OwnTeam:
                for (uint8_t i = 0; i < own.pets.size(); ++i)
                    if (own.pets[i].Alive())
                        targets.emplace_back(side, i);
                break;
        }

        if (eff.type == EffectType::SetWeather)
        {
            if (CheckCondition(side, eff, enemy.Active(), actedFirst))
                SetWeather(eff.auraId, eff.duration, ability.family, self.power);
            return;
        }
        if (targets.empty())
            return;

        PetState const& condTarget = _teams[targets.front().first].pets[targets.front().second];
        if (!CheckCondition(side, eff, condTarget, actedFirst))
            return;

        bool const offensive = targets.front().first == enemySide &&
            (eff.type == EffectType::Damage || eff.type == EffectType::DamagePct || eff.type == EffectType::DamageExecute ||
             eff.type == EffectType::ApplyAura || eff.type == EffectType::SwapEnemy || eff.type == EffectType::RemoveAuras);

        for (auto const& [tSide, tSlot] : targets)
        {
            PetState& target = _teams[tSide].pets[tSlot];
            if (!target.Alive())
                continue;

            if (offensive)
            {
                bool hit;
                if ((eff.flags & EFFECT_OWN_HIT_ROLL) || !turnRolled)
                {
                    hit = RollHit(self, target, eff);
                    if (!(eff.flags & EFFECT_OWN_HIT_ROLL))
                    {
                        turnRolled = true;
                        turnHit = hit;
                    }
                }
                else
                    hit = turnHit;
                if (!hit)
                {
                    Emit(EventType::Miss, tSide, tSlot, 0, ability.id);
                    if (eff.flags & EFFECT_STOP_ON_MISS)
                        stop = true;
                    continue;
                }
            }

            switch (eff.type)
            {
                case EffectType::Damage:
                case EffectType::DamageExecute:
                {
                    int32_t points = eff.points;
                    if (eff.type == EffectType::DamageExecute)
                    {
                        int32_t const threshold = eff.cond == Condition::None && eff.condValue ? eff.condValue : 25;
                        if (target.health * 100 < target.maxHealth * threshold)
                            points *= 2;
                    }
                    for (uint8_t h = 0; h < std::max<uint8_t>(1, eff.hits); ++h)
                    {
                        if (!target.Alive())
                            break;
                        DealDamage(side, tSide, tSlot, ScaledPoints(points, self.power), ability.family, ability.id, 0,
                                   !(eff.flags & EFFECT_NO_CRIT), AuraMod(self, &AuraDef::modCrit));
                    }
                    break;
                }
                case EffectType::DamagePct:
                    DealDamage(side, tSide, tSlot, target.maxHealth * eff.points / 100, FAMILY_NONE, ability.id, 0, false, 0);
                    break;
                case EffectType::Heal:
                    Heal(tSide, tSlot, ScaledPoints(eff.points, self.power), ability.id, 0);
                    break;
                case EffectType::HealPct:
                    Heal(tSide, tSlot, target.maxHealth * eff.points / 100, ability.id, 0);
                    break;
                case EffectType::ApplyAura:
                    ApplyAura(side, tSide, tSlot, eff.auraId, eff.duration, ability.family, self.power);
                    break;
                case EffectType::RemoveAuras:
                    for (size_t i = target.auras.size(); i-- > 0;)
                        RemoveAura(tSide, tSlot, i);
                    break;
                case EffectType::SelfDamagePct:
                {
                    int32_t const dmg = std::max(1, self.maxHealth * eff.points / 100);
                    self.health = std::max(0, self.health - dmg);
                    Emit(EventType::Damage, side, own.active, dmg, ability.id);
                    if (self.health <= 0 && self.undeadRounds == 0)
                        HandleDeath(side, own.active);
                    break;
                }
                case EffectType::SwapEnemy:
                {
                    if (tSide != enemySide || IsRooted(enemySide))
                        break;
                    std::vector<uint8_t> options;
                    for (uint8_t i = 0; i < enemy.pets.size(); ++i)
                        if (i != enemy.active && enemy.pets[i].health > 0)
                            options.push_back(i);
                    if (!options.empty())
                        DoSwap(enemySide, options[Roll(int(options.size()))]);
                    break;
                }
                default:
                    break;
            }
        }
    }

    void Battle::DealDamage(uint8_t srcSide, uint8_t tgtSide, uint8_t tgtSlot, int32_t amount, Family family, uint32_t id,
                            uint8_t flags, bool canCrit, int32_t critBonus)
    {
        PetState& target = _teams[tgtSide].pets[tgtSlot];
        if (!target.Alive() || amount <= 0)
            return;
        if (target.undeadRounds > 0)
        {
            Emit(EventType::Blocked, tgtSide, tgtSlot, 0, id);
            return;
        }

        bool const tick = flags & HIT_TICK;
        PetState& attacker = _teams[srcSide].Active();
        float dmg = float(amount);

        if (family != FAMILY_NONE)
        {
            float const mod = _lib.FamilyModifier(family, target.family);
            if (mod > 1.0f)
                flags |= HIT_STRONG;
            else if (mod < 1.0f)
                flags |= HIT_WEAK;
            dmg *= mod;

            if (_weather.auraId)
                if (AuraDef const* w = _lib.Aura(_weather.auraId))
                    if (w->weatherFamily == family)
                        dmg *= (100.0f + w->weatherPct) / 100.0f;
        }

        if (!tick)
        {
            dmg *= std::max(0, 100 + AuraMod(attacker, &AuraDef::modDamageDone)) / 100.0f;
            if (WeatherApplies(attacker))
                dmg *= std::max(0, 100 + WeatherMod(&AuraDef::modDamageDone)) / 100.0f;
            if (attacker.family == FAMILY_DRAGONKIN && attacker.dragonkinBonus)
                dmg *= 1.5f;
            if (attacker.family == FAMILY_BEAST && attacker.health * 4 < attacker.maxHealth)
                dmg *= 1.25f;
        }

        int32_t takenPct = 100 + AuraMod(target, &AuraDef::modDamageTaken);
        if (WeatherApplies(target))
            takenPct += WeatherMod(&AuraDef::modDamageTaken);
        dmg *= std::max(0, takenPct) / 100.0f;

        if (tick && target.family == FAMILY_AQUATIC)
            dmg *= 0.75f;

        if (canCrit && !tick && Roll(100) < 5 + critBonus)
        {
            dmg *= 1.5f;
            flags |= HIT_CRIT;
        }

        int32_t d = dmg > 0.0f ? std::max(1, int32_t(std::lround(dmg))) : 0;
        if (target.family == FAMILY_MAGIC)
            d = std::min(d, std::max(1, target.maxHealth * 35 / 100));

        // Blocken und Schilde
        for (size_t i = 0; i < target.auras.size() && d > 0; ++i)
        {
            AuraState& a = target.auras[i];
            if (a.blocksLeft > 0)
            {
                Emit(EventType::Blocked, tgtSide, tgtSlot, d, id);
                if (--a.blocksLeft == 0)
                    RemoveAura(tgtSide, tgtSlot, i);
                return;
            }
        }
        for (size_t i = 0; i < target.auras.size() && d > 0;)
        {
            AuraState& a = target.auras[i];
            if (a.shieldLeft > 0)
            {
                int32_t const absorb = std::min(a.shieldLeft, d);
                a.shieldLeft -= absorb;
                d -= absorb;
                Emit(EventType::Absorbed, tgtSide, tgtSlot, absorb, id);
                if (a.shieldLeft == 0)
                {
                    RemoveAura(tgtSide, tgtSlot, i);
                    continue;
                }
            }
            ++i;
        }
        if (d <= 0)
            return;

        bool const wasAboveHalf = target.health * 2 >= target.maxHealth;
        target.health = std::max(0, target.health - d);
        Emit(EventType::Damage, tgtSide, tgtSlot, d, id, flags);

        if (!tick && srcSide != tgtSide && attacker.Alive())
        {
            if (attacker.family == FAMILY_HUMANOID && attacker.humanoidRound != _round)
            {
                attacker.humanoidRound = _round;
                int32_t const heal = std::max(1, attacker.maxHealth * 4 / 100);
                if (attacker.health < attacker.maxHealth)
                {
                    Emit(EventType::Passive, srcSide, _teams[srcSide].active, 0, FAMILY_HUMANOID);
                    Heal(srcSide, _teams[srcSide].active, heal, 0, 0);
                }
            }
            if (attacker.family == FAMILY_DRAGONKIN && wasAboveHalf && target.health * 2 < target.maxHealth)
                attacker.dragonkinPending = true;
        }

        if (target.health <= 0)
            HandleDeath(tgtSide, tgtSlot);
    }

    void Battle::Heal(uint8_t side, uint8_t slot, int32_t amount, uint32_t id, uint8_t flags)
    {
        PetState& pet = _teams[side].pets[slot];
        if (pet.health <= 0 || amount <= 0)
            return;
        int32_t pct = 100 + AuraMod(pet, &AuraDef::modHealingTaken);
        if (WeatherApplies(pet))
            pct += WeatherMod(&AuraDef::modHealingTaken);
        int32_t const healed = int32_t(std::lround(amount * std::max(0, pct) / 100.0f));
        int32_t const gained = std::min(pet.maxHealth, pet.health + healed) - pet.health;
        if (gained <= 0)
            return;
        pet.health += gained;
        Emit(EventType::Heal, side, slot, gained, id, flags);
    }

    void Battle::ApplyAura(uint8_t casterSide, uint8_t side, uint8_t slot, uint32_t auraId, uint8_t duration,
                           Family family, int32_t power)
    {
        AuraDef const* def = _lib.Aura(auraId);
        if (!def)
            return;
        if (def->flags & AURA_WEATHER)
        {
            SetWeather(auraId, duration, family, power);
            return;
        }
        PetState& pet = _teams[side].pets[slot];
        if (!pet.Alive())
            return;
        if (def->flags & AURA_STUN)
        {
            if (pet.family == FAMILY_CRITTER)
            {
                Emit(EventType::Passive, side, slot, 0, FAMILY_CRITTER);
                return;
            }
            if (pet.stunImmuneRounds > 0)
            {
                Emit(EventType::Miss, side, slot, 0, auraId);
                return;
            }
        }
        if (pet.family == FAMILY_CRITTER && (def->flags & AURA_ROOT))
        {
            Emit(EventType::Passive, side, slot, 0, FAMILY_CRITTER);
            return;
        }

        int16_t dur = int16_t(duration ? duration : def->duration);
        // Betäubung soll genau eine Handlung kosten: hat das Ziel in dieser Runde schon gehandelt,
        // wirkt sie in der nächsten.
        if ((def->flags & AURA_STUN) && _actedThisRound[side] && dur > 0)
            ++dur;
        if (AuraState* existing = pet.FindAura(auraId))
        {
            existing->stacks = uint8_t(std::min<int>(def->maxStacks ? def->maxStacks : 1, existing->stacks + 1));
            existing->remaining = dur;
            existing->sourcePower = power;
            existing->sourceFamily = family;
            existing->casterSide = casterSide;
            if (def->shieldPoints)
                existing->shieldLeft = ScaledPoints(def->shieldPoints, power);
            existing->blocksLeft = def->blockCount;
            Emit(EventType::AuraApplied, side, slot, dur, auraId, existing->stacks);
            return;
        }
        AuraState a;
        a.auraId = auraId;
        a.remaining = dur;
        a.sourceFamily = family;
        a.sourcePower = power;
        a.casterSide = casterSide;
        a.shieldLeft = def->shieldPoints ? ScaledPoints(def->shieldPoints, power) : 0;
        a.blocksLeft = def->blockCount;
        pet.auras.push_back(a);
        if (pet.lockedSlot != 255 && (def->flags & AURA_STUN))
            pet.lockedSlot = 255;
        Emit(EventType::AuraApplied, side, slot, dur, auraId, 1);
    }

    void Battle::RemoveAura(uint8_t side, uint8_t slot, size_t index)
    {
        PetState& pet = _teams[side].pets[slot];
        if (index >= pet.auras.size())
            return;
        uint32_t const id = pet.auras[index].auraId;
        AuraDef const* def = _lib.Aura(id);
        if (def && (def->flags & AURA_STUN))
            pet.stunImmuneRounds = 3; // läuft am Ende dieser Runde auf 2 → zwei Runden immun
        pet.auras.erase(pet.auras.begin() + std::ptrdiff_t(index));
        Emit(EventType::AuraFaded, side, slot, 0, id);
    }

    void Battle::SetWeather(uint32_t auraId, uint8_t duration, Family family, int32_t power)
    {
        AuraDef const* def = _lib.Aura(auraId);
        if (!def)
            return;
        _weather = AuraState();
        _weather.auraId = auraId;
        _weather.remaining = int16_t(duration ? duration : def->duration);
        _weather.sourceFamily = family;
        _weather.sourcePower = power;
        Emit(EventType::Weather, 0, 0, _weather.remaining, auraId);
    }

    void Battle::HandleDeath(uint8_t side, uint8_t slot)
    {
        PetState& pet = _teams[side].pets[slot];
        if (pet.family == FAMILY_UNDEAD && !pet.undeadUsed)
        {
            pet.undeadUsed = true;
            pet.undeadRounds = 2; // Rest dieser Runde + die nächste
            Emit(EventType::Passive, side, slot, 0, FAMILY_UNDEAD);
            return;
        }
        if (pet.family == FAMILY_MECHANICAL && !pet.mechanicalUsed)
        {
            pet.mechanicalUsed = true;
            pet.health = std::max(1, pet.maxHealth * 20 / 100);
            Emit(EventType::Passive, side, slot, 0, FAMILY_MECHANICAL);
            Emit(EventType::Revive, side, slot, pet.health);
            return;
        }
        pet.lockedSlot = 255;
        pet.undeadRounds = 0;
        while (!pet.auras.empty())
            RemoveAura(side, slot, pet.auras.size() - 1);
        Emit(EventType::Death, side, slot);
    }

    void Battle::EndOfRound()
    {
        // Effekte über Zeit
        for (uint8_t side = 0; side < 2; ++side)
        {
            TeamState& team = _teams[side];
            for (uint8_t slot = 0; slot < team.pets.size(); ++slot)
            {
                for (size_t i = 0; i < team.pets[slot].auras.size(); ++i)
                {
                    PetState& pet = team.pets[slot];
                    if (!pet.Alive())
                        break;
                    AuraState const a = pet.auras[i];
                    AuraDef const* def = _lib.Aura(a.auraId);
                    if (!def || def->tick == TickType::None)
                        continue;
                    int32_t const scaled = ScaledPoints(def->tickPoints, a.sourcePower) * a.stacks;
                    switch (def->tick)
                    {
                        case TickType::Damage:
                            DealDamage(a.casterSide, side, slot, scaled, a.sourceFamily, a.auraId, HIT_TICK, false, 0);
                            break;
                        case TickType::DamagePct:
                            DealDamage(a.casterSide, side, slot, pet.maxHealth * def->tickPoints / 100 * a.stacks,
                                       FAMILY_NONE, a.auraId, HIT_TICK, false, 0);
                            break;
                        case TickType::Heal:
                            Heal(side, slot, scaled, a.auraId, HIT_TICK);
                            break;
                        case TickType::HealPct:
                            Heal(side, slot, pet.maxHealth * def->tickPoints / 100 * a.stacks, a.auraId, HIT_TICK);
                            break;
                        default:
                            break;
                    }
                }
            }
        }

        // Wetter mit Wirkung pro Runde (z. B. Sandsturm) trifft die aktiven Haustiere
        if (_weather.auraId)
            if (AuraDef const* w = _lib.Aura(_weather.auraId))
                if (w->tick != TickType::None)
                    for (uint8_t side = 0; side < 2; ++side)
                    {
                        PetState& pet = _teams[side].Active();
                        if (!pet.Alive() || !WeatherApplies(pet))
                            continue;
                        int32_t const scaled = ScaledPoints(w->tickPoints, _weather.sourcePower);
                        if (w->tick == TickType::Damage || w->tick == TickType::DamagePct)
                        {
                            int32_t const amount = w->tick == TickType::Damage ? scaled : pet.maxHealth * w->tickPoints / 100;
                            DealDamage(side ^ 1, side, _teams[side].active, amount, FAMILY_NONE, w->id, HIT_TICK, false, 0);
                        }
                        else
                        {
                            int32_t const amount = w->tick == TickType::Heal ? scaled : pet.maxHealth * w->tickPoints / 100;
                            Heal(side, _teams[side].active, amount, w->id, HIT_TICK);
                        }
                    }

        // Ablauf von Auren (dauerhafte Auren mit Dauer 0 bleiben)
        for (uint8_t side = 0; side < 2; ++side)
        {
            TeamState& team = _teams[side];
            for (uint8_t slot = 0; slot < team.pets.size(); ++slot)
            {
                for (size_t i = team.pets[slot].auras.size(); i-- > 0;)
                {
                    PetState& pet = team.pets[slot];
                    if (i >= pet.auras.size())
                        continue;
                    AuraState& a = pet.auras[i];
                    AuraDef const* def = _lib.Aura(a.auraId);
                    if (!def || (def->duration == 0 && a.remaining == 0))
                        continue;
                    if (--a.remaining > 0)
                        continue;
                    AuraState const expired = a;
                    RemoveAura(side, slot, i);
                    if (def->expireDamage && pet.Alive())
                        DealDamage(expired.casterSide, side, slot, ScaledPoints(def->expireDamage, expired.sourcePower),
                                   expired.sourceFamily, expired.auraId, HIT_TICK, false, 0);
                }
            }
        }

        if (_weather.auraId)
        {
            AuraDef const* w = _lib.Aura(_weather.auraId);
            if (w && w->duration > 0 && --_weather.remaining <= 0)
            {
                _weather = AuraState();
                Emit(EventType::Weather, 0, 0, 0, 0);
            }
        }

        for (uint8_t side = 0; side < 2; ++side)
        {
            for (uint8_t slot = 0; slot < _teams[side].pets.size(); ++slot)
            {
                PetState& pet = _teams[side].pets[slot];
                for (uint8_t& cd : pet.cooldowns)
                    if (cd > 0)
                        --cd;
                if (pet.stunImmuneRounds > 0)
                    --pet.stunImmuneRounds;
                pet.dragonkinBonus = pet.dragonkinPending;
                pet.dragonkinPending = false;
                if (pet.undeadRounds > 0 && --pet.undeadRounds == 0)
                {
                    pet.health = 0;
                    pet.lockedSlot = 255;
                    while (!pet.auras.empty())
                        RemoveAura(side, slot, pet.auras.size() - 1);
                    Emit(EventType::Death, side, slot);
                }
            }
        }
    }

    // ---- KI ------------------------------------------------------------------------------------

    float Battle::ExpectedDamage(uint8_t side, uint8_t slot) const
    {
        PetState const& pet = _teams[side].Active();
        PetState const& enemy = _teams[side ^ 1].Active();
        AbilityDef const* ab = slot < 3 ? _lib.Ability(pet.abilities[slot]) : nullptr;
        if (!ab || ab->turns.empty())
            return 0.0f;
        float total = 0.0f;
        float const mod = _lib.FamilyModifier(ab->family, enemy.family);
        for (auto const& turn : ab->turns)
            for (EffectDef const& eff : turn)
            {
                float const acc = eff.accuracy / 100.0f * eff.chance / 100.0f;
                switch (eff.type)
                {
                    case EffectType::Damage:
                    case EffectType::DamageExecute:
                        total += ScaledPoints(eff.points, pet.power) * std::max<uint8_t>(1, eff.hits) * mod * acc *
                                 (eff.target == Target::EnemyTeam ? 1.5f : 1.0f);
                        break;
                    case EffectType::DamagePct:
                        total += enemy.maxHealth * eff.points / 100.0f * acc;
                        break;
                    case EffectType::ApplyAura:
                        if (AuraDef const* a = _lib.Aura(eff.auraId))
                        {
                            if (a->tick == TickType::Damage && !enemy.HasAura(a->id))
                                total += ScaledPoints(a->tickPoints, pet.power) * mod * a->duration * 0.6f * acc;
                            if (a->expireDamage && !enemy.HasAura(a->id))
                                total += ScaledPoints(a->expireDamage, pet.power) * mod * 0.6f * acc;
                        }
                        break;
                    default:
                        break;
                }
            }
        return total / float(ab->turns.size());
    }

    Action ChooseAction(Battle const& battle, uint8_t side, std::mt19937& rng)
    {
        TeamState const& team = battle.Team(side);
        TeamState const& enemy = battle.Team(side ^ 1);
        Library const& lib = battle.Lib();
        std::uniform_real_distribution<float> noise(0.85f, 1.15f);

        auto matchup = [&](PetState const& pet) {
            // wie gut passen die Fähigkeiten dieses Haustiers gegen den aktiven Gegner?
            float best = 0.0f;
            for (uint32_t id : pet.abilities)
                if (AbilityDef const* ab = lib.Ability(id))
                    best = std::max(best, lib.FamilyModifier(ab->family, enemy.Active().family));
            return best;
        };

        if (!team.Active().Alive() || team.mustSwap)
        {
            int bestIdx = -1;
            float bestScore = -1.0f;
            for (uint8_t i = 0; i < team.pets.size(); ++i)
            {
                if (!battle.CanSwapTo(side, i))
                    continue;
                PetState const& p = team.pets[i];
                float const score = (float(p.health) / float(p.maxHealth) + matchup(p)) * noise(rng);
                if (score > bestScore)
                {
                    bestScore = score;
                    bestIdx = i;
                }
            }
            if (bestIdx >= 0)
                return { ActionType::Swap, uint8_t(bestIdx) };
            return { ActionType::Pass, 0 };
        }

        PetState const& pet = team.Active();
        float const hpPct = float(pet.health) / float(pet.maxHealth);
        float bestScore = 0.0f;
        int bestSlot = -1;
        float avgDamage = 0.0f;
        int usable = 0;
        for (uint8_t slot = 0; slot < 3; ++slot)
            if (battle.CanUseAbility(side, slot))
            {
                avgDamage += battle.ExpectedDamage(side, slot);
                ++usable;
            }
        avgDamage = usable ? avgDamage / usable : 0.0f;

        for (uint8_t slot = 0; slot < 3; ++slot)
        {
            if (!battle.CanUseAbility(side, slot))
                continue;
            AbilityDef const* ab = lib.Ability(pet.abilities[slot]);
            float score = battle.ExpectedDamage(side, slot);
            for (auto const& turn : ab->turns)
                for (EffectDef const& eff : turn)
                {
                    if ((eff.type == EffectType::Heal || eff.type == EffectType::HealPct) &&
                        (eff.target == Target::Self || eff.target == Target::OwnTeam))
                    {
                        float const amount = eff.type == EffectType::Heal ? eff.points * (1.0f + pet.power / 20.0f)
                                                                           : pet.maxHealth * eff.points / 100.0f;
                        score += hpPct < 0.5f ? amount * 1.3f : (hpPct < 0.8f ? amount * 0.4f : 0.0f);
                    }
                    if (eff.type == EffectType::ApplyAura)
                        if (AuraDef const* a = lib.Aura(eff.auraId))
                        {
                            bool const onSelf = eff.target == Target::Self || eff.target == Target::OwnTeam;
                            PetState const& holder = onSelf ? pet : enemy.Active();
                            if (holder.HasAura(a->id))
                                score *= 0.7f;
                            else if (a->tick == TickType::None && !a->expireDamage)
                                score += avgDamage * 0.6f + 10.0f;
                        }
                    if (eff.type == EffectType::SetWeather && battle.WeatherAura() != eff.auraId)
                        score += avgDamage * 0.5f + 10.0f;
                }
            score *= noise(rng);
            if (score > bestScore || bestSlot < 0)
            {
                bestScore = score;
                bestSlot = slot;
            }
        }

        // schlechtes Duell und wenig Leben: ab und zu auswechseln
        if (bestSlot >= 0 && hpPct < 0.35f && !battle.IsRooted(side) && matchup(pet) < 1.0f &&
            std::uniform_int_distribution<int>(0, 3)(rng) == 0)
            for (uint8_t i = 0; i < team.pets.size(); ++i)
                if (battle.CanSwapTo(side, i) && matchup(team.pets[i]) >= 1.0f &&
                    team.pets[i].health * 2 > team.pets[i].maxHealth)
                    return { ActionType::Swap, i };

        if (bestSlot >= 0)
            return { ActionType::Ability, uint8_t(bestSlot) };
        return { ActionType::Pass, 0 };
    }
}
