<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

#[Fillable([
    'date_time',
    'venue_id',
    'name',
    'home_team_id',
    'away_team_id',
    'competition_type',
    'committee',
    'status',
    'required_roles',
    'extra_team_names',
    'required_referees',
])]
class RugbyMatch extends Model
{
    protected $table = 'matches';

    protected $casts = [
        'date_time' => 'datetime',
        'required_roles' => 'array',
        'extra_team_names' => 'array',
    ];

    /** Tutti i tipi di competizione ammessi. */
    public const COMPETITION_TYPES = [
        'Campionato', 'Coppa', 'Amichevole', 'Internazionale', 'Concentramento', 'Torneo',
    ];

    /** Comitati regionali di competenza territoriale (il primo è il default). */
    public const COMMITTEES = ['Abruzzo', 'Lazio', 'Marche'];

    public const DEFAULT_COMMITTEE = 'Abruzzo';

    /** Tipi che coinvolgono 3+ squadre (gestiti via pivot match_team). */
    public const MULTI_TEAM_TYPES = ['Concentramento', 'Torneo'];

    /**
     * Figure di gara extra selezionabili via checkbox alla creazione della gara.
     * Ogni chiave produce uno o più ruoli di designazione (i giudici di linea sono sempre due).
     */
    /** Nell'ordine canonico di visualizzazione/gestione (Arbitro sempre primo, non elencato qui). */
    public const EXTRA_ROLE_OPTIONS = [
        'linesmen' => ['label' => 'Giudici di linea (2)', 'roles' => ['Assistente 1', 'Assistente 2']],
        'fourth' => ['label' => '4° uomo', 'roles' => ['4° uomo']],
        'fifth' => ['label' => '5° uomo', 'roles' => ['5° uomo']],
        'director' => ['label' => 'Direttore di concentramento', 'roles' => ['Direttore di concentramento']],
        'evaluator' => ['label' => 'Valutatore', 'roles' => ['Valutatore']],
        'tutor' => ['label' => 'Tutor', 'roles' => ['Tutor']],
    ];

    /** Gare della settimana (lunedì–domenica) che contiene $weekStart; whereDate perché in SQLite il confronto datetime/data è inaffidabile. */
    public function scopeInWeek(Builder $query, Carbon $weekStart): Builder
    {
        $weekStart = $weekStart->copy()->startOfWeek(Carbon::MONDAY);

        return $query
            ->whereDate('date_time', '>=', $weekStart->toDateString())
            ->whereDate('date_time', '<=', $weekStart->copy()->endOfWeek(Carbon::SUNDAY)->toDateString());
    }

    /** Gare di una categoria, desunta dalle squadre: casa/ospite per le gare singole, pivot per Concentramenti/Tornei. */
    public function scopeInCategory(Builder $query, string $category): Builder
    {
        return $query->where(function ($q) use ($category) {
            $q->whereHas('homeTeam', fn ($t) => $t->where('league_division', $category))
                ->orWhereHas('awayTeam', fn ($t) => $t->where('league_division', $category))
                ->orWhereHas('teams', fn ($t) => $t->where('league_division', $category));
        });
    }

    /** Ruolo sempre previsto su ogni gara. */
    public const DEFAULT_ROLE = 'Arbitro';

    /** Ruoli previsti per questa gara (sempre con l'Arbitro). */
    public function requiredRoles(): array
    {
        return $this->required_roles ?: [self::DEFAULT_ROLE];
    }

    /** Calcola l'elenco dei ruoli previsti a partire dalle chiavi checkbox selezionate, nell'ordine canonico. */
    public static function rolesFromExtraKeys(array $extraKeys): array
    {
        $roles = [self::DEFAULT_ROLE];

        foreach (self::EXTRA_ROLE_OPTIONS as $key => $option) {
            if (in_array($key, $extraKeys, true)) {
                $roles = array_merge($roles, $option['roles']);
            }
        }

        return array_values(array_unique($roles));
    }

    /** Designazioni della gara ordinate secondo l'ordine canonico dei ruoli. */
    public function designationsOrdered()
    {
        $order = Designation::ROLES;

        return $this->designations
            ->sortBy(function ($d) use ($order) {
                $index = array_search($d->role, $order, true);

                return $index === false ? count($order) : $index;
            })
            ->values();
    }

    /** Reverse-map: chiavi checkbox attualmente selezionate per questa gara (per il form di modifica). */
    public function selectedExtraKeys(): array
    {
        $current = $this->requiredRoles();
        $keys = [];

        foreach (self::EXTRA_ROLE_OPTIONS as $key => $option) {
            // La chiave è selezionata se tutti i suoi ruoli sono presenti tra quelli previsti
            if (! array_diff($option['roles'], $current)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    // A match is played at a venue
    public function venue()
    {
        return $this->belongsTo(Venue::class, 'venue_id');
    }

    // A match belongs to a home team
    public function homeTeam()
    {
        return $this->belongsTo(Team::class, 'home_team_id');
    }

    // A match belongs to an away team
    public function awayTeam()
    {
        return $this->belongsTo(Team::class, 'away_team_id');
    }

    // Squadre partecipanti per Concentramenti e Tornei (pivot)
    public function teams()
    {
        return $this->belongsToMany(Team::class, 'match_team', 'match_id', 'team_id');
    }

    // A match can have many designations (uno per ruolo nelle gare singole, più arbitri negli eventi)
    public function designations()
    {
        return $this->hasMany(Designation::class, 'match_id');
    }

    /** Designazioni attive, cioè non rifiutate/cancellate. */
    public function activeDesignations()
    {
        return $this->designations->where('status', '!=', 'cancelled');
    }

    /** Vero se ogni ruolo previsto ha una designazione attiva (non rifiutata/cancellata). */
    public function isFullyDesignated(): bool
    {
        $active = $this->activeDesignations();
        $activeRoles = $active->pluck('role');

        if (! collect($this->requiredRoles())->diff($activeRoles)->isEmpty()) {
            return false;
        }

        $arbitriCount = $active->where('role', self::DEFAULT_ROLE)->count();

        return $arbitriCount >= $this->requiredRefereesCount();
    }

    /**
     * Ruoli ancora da designare: gli Arbitri mancanti rispetto al numero richiesto
     * (uno o più negli eventi multi-squadra) più gli altri ruoli previsti senza designazione attiva.
     */
    public function missingRoleLabels(): array
    {
        $active = $this->activeDesignations();

        $arbitriMissing = max(0, $this->requiredRefereesCount() - $active->where('role', self::DEFAULT_ROLE)->count());

        $otherMissing = collect($this->requiredRoles())
            ->reject(fn ($role) => $role === self::DEFAULT_ROLE)
            ->diff($active->pluck('role'))
            ->values();

        return array_merge(array_fill(0, $arbitriMissing, self::DEFAULT_ROLE), $otherMissing->all());
    }

    /** Numero minimo di arbitri richiesti per questa gara (di norma 1, configurabile nei Tornei). */
    public function requiredRefereesCount(): int
    {
        return $this->required_referees ?: 1;
    }

    /** Nomi delle squadre esterne (non presenti in anagrafica) aggiunte solo per questo Torneo. */
    public function extraTeamNames(): array
    {
        return $this->extra_team_names ?: [];
    }

    /** Nomi di tutte le squadre partecipanti: quelle in anagrafica più quelle esterne del Torneo. */
    public function participantNames()
    {
        return $this->participatingTeams()->pluck('name')->merge($this->extraTeamNames())->values();
    }

    /** Vero se esiste almeno una partita futura non ancora completamente designata. */
    public static function hasMatchesNeedingDesignation(): bool
    {
        return static::with('designations')
            ->where('date_time', '>=', now())
            ->get()
            ->contains(fn ($m) => ! $m->isFullyDesignated());
    }

    /** Vero se l'evento coinvolge più squadre (Concentramento / Torneo). */
    public function isMultiTeam(): bool
    {
        return in_array($this->competition_type, self::MULTI_TEAM_TYPES, true);
    }

    /** Squadre coinvolte: pivot per gli eventi multi-squadra, casa+ospite per le partite singole. */
    public function participatingTeams()
    {
        if ($this->isMultiTeam()) {
            return $this->teams;
        }

        return collect([$this->homeTeam, $this->awayTeam])->filter()->values();
    }

    /** Etichetta leggibile dell'incontro per liste, report ed email. */
    public function getLabelAttribute(): string
    {
        if ($this->isMultiTeam()) {
            if ($this->name) {
                return $this->name;
            }

            // Evita di idratare l'intera relazione (e l'N+1) se 'teams' non è già caricata
            $count = $this->relationLoaded('teams') ? $this->teams->count() : $this->teams()->count();
            $count += count($this->extraTeamNames());

            return $this->competition_type.' · '.$count.' squadre';
        }

        return ($this->homeTeam->name ?? 'N/A').' vs '.($this->awayTeam->name ?? 'N/A');
    }

    /** Etichetta leggibile del campo di gioco per liste, report ed email. */
    public function getVenueLabelAttribute(): string
    {
        return $this->venue->label ?? '—';
    }

    /** Categoria/campionato della gara (es. "Serie A", "U18"), desunta dalle squadre coinvolte. */
    public function getCategoryLabelAttribute(): ?string
    {
        if ($this->isMultiTeam()) {
            $divisions = ($this->relationLoaded('teams') ? $this->teams : $this->teams()->get())
                ->pluck('league_division')
                ->filter()
                ->unique()
                ->values();

            if ($divisions->isEmpty()) {
                return null;
            }

            return $divisions->count() === 1 ? $divisions->first() : $divisions->implode(', ');
        }

        return $this->homeTeam->league_division ?? $this->awayTeam->league_division ?? null;
    }

    /** Posizione della gara in Team::CATEGORY_ORDER: per le gare con più categorie conta la più alta. */
    public function categoryRank(): int
    {
        $divisions = $this->isMultiTeam()
            ? ($this->relationLoaded('teams') ? $this->teams : $this->teams()->get())->pluck('league_division')
            : collect([$this->homeTeam->league_division ?? $this->awayTeam->league_division ?? null]);

        return $divisions->map(fn ($division) => Team::categoryRank($division))->min() ?? Team::categoryRank(null);
    }

    /** Ordina le gare per categoria (Team::CATEGORY_ORDER) e, a parità di categoria, per data e ora. */
    public static function sortByCategory(Collection $matches): Collection
    {
        return $matches->sortBy([
            fn ($a, $b) => $a->categoryRank() <=> $b->categoryRank(),
            fn ($a, $b) => $a->date_time <=> $b->date_time,
        ])->values();
    }
}
