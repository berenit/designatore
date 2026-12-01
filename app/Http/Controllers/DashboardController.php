<?php

namespace App\Http\Controllers;

use App\Models\Designation;
use App\Models\Referee;
use App\Models\RugbyMatch;
use App\Models\Team;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function public(Request $request)
    {
        $category = $request->query('category');
        $isAuthenticated = $request->user() !== null;

        // Settimana (lunedì–domenica): chi ha fatto il login può scorrerle, i visitatori vedono solo la corrente
        $currentWeekStart = now()->startOfWeek(Carbon::MONDAY)->startOfDay();
        $weekStart = $isAuthenticated ? $this->requestedWeekStart($request) : $currentWeekStart->copy();
        $weekEnd = $weekStart->copy()->endOfWeek(Carbon::SUNDAY)->endOfDay();
        $isCurrentWeek = $weekStart->equalTo($currentWeekStart);

        // Ai visitatori non autenticati il nome dell'arbitro è mostrato solo dal giovedì in poi
        $showRefereeNames = $isAuthenticated
            || now()->greaterThanOrEqualTo($weekStart->copy()->next(Carbon::THURSDAY));

        $upcomingMatches = RugbyMatch::with([
            'homeTeam', 'awayTeam', 'teams', 'venue',
            'designations' => fn ($query) => $this->onlyVisibleEvaluators($query, $request),
            'designations.referee',
        ])
            // Agli arbitri si segnala solo che il Valutatore c'è, senza dire chi è
            ->when($request->user()?->isReferee(), fn ($query) => $query->withExists([
                'designations as has_evaluator' => fn ($q) => $q
                    ->where('role', Designation::EVALUATOR_ROLE)
                    ->where('status', '!=', 'cancelled'),
            ]))
            // Scorrendo le settimane passate servono anche le partite già concluse
            ->whereIn('status', $isAuthenticated ? ['scheduled', 'completed'] : ['scheduled'])
            ->whereDate('date_time', '>=', $weekStart->toDateString())
            ->whereDate('date_time', '<=', $weekEnd->toDateString())
            ->when($category, fn ($query, $category) => $query->inCategory($category))
            ->orderBy('date_time')
            ->get();

        $upcomingMatches = RugbyMatch::sortByCategory($upcomingMatches);

        $categories = Team::orderedCategories();

        return view('dashboard.public', compact('upcomingMatches', 'categories', 'category', 'weekStart', 'weekEnd', 'showRefereeNames', 'isCurrentWeek', 'isAuthenticated'));
    }

    /**
     * Il Valutatore è riservato alla gestione: filtrato dalla query, non compare neppure nel conteggio arbitri.
     * Gli arbitri lo vedono dal giorno dopo la partita, salvo che abbia rifiutato; i visitatori mai.
     */
    private function onlyVisibleEvaluators($query, Request $request)
    {
        $user = $request->user();

        if ($user && ! $user->isReferee()) {
            return $query;
        }

        return $query->where(function ($visible) use ($user) {
            $visible->where('role', '!=', Designation::EVALUATOR_ROLE)
                ->when($user, fn ($q) => $q->orWhere(fn ($revealed) => $revealed
                    ->where('status', '!=', 'cancelled')
                    ->whereHas('match', fn ($match) => $match->whereDate('date_time', '<', today()->toDateString()))));
        });
    }

    /** Lunedì della settimana richiesta con ?week=AAAA-MM-GG; se assente o non valida, la settimana corrente. */
    private function requestedWeekStart(Request $request): Carbon
    {
        $week = $request->query('week');

        $date = is_string($week) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $week)
            ? Carbon::createFromFormat('!Y-m-d', $week)
            : null;

        // createFromFormat accetta date come il 31 febbraio spostandole al mese dopo: vanno scartate
        $isValid = $date && $date->format('Y-m-d') === $week;

        return ($isValid ? $date : now())->startOfWeek(Carbon::MONDAY)->startOfDay();
    }

    public function private(Request $request)
    {
        if ($request->user()->isReferee()) {
            return redirect()->route('home');
        }

        [$availableReferees, $partiallyAvailableReferees] = $this->weekRefereeAvailability();
        $unavailableReferees = $this->weekUnavailableReferees();

        $stats = [
            // Solo chi può arbitrare in campo: i Fuori Ruolo (solo Tutor/Valutatore) restano fuori dal riquadro
            'referees' => Referee::where('license_level', '!=', Referee::FUORI_RUOLO)->count(),
            'available_referees' => $availableReferees,
            'teams' => Team::count(),
            // Solo la settimana corrente (lunedì–domenica), escluse le partite già giocate
            'upcoming_matches' => RugbyMatch::where('status', 'scheduled')->inWeek(now())->where('date_time', '>=', now())->count(),
            // Designazioni delle partite della settimana corrente (lunedì–domenica)
            'pending_designations' => Designation::where('status', 'pending')->whereHas('match', fn ($q) => $q->inWeek(now()))->count(),
            'confirmed_designations' => Designation::where('status', 'confirmed')->whereHas('match', fn ($q) => $q->inWeek(now()))->count(),
            // Solo la settimana corrente (lunedì–domenica), escluse le partite già giocate
            'matches_without_designation' => RugbyMatch::where('status', 'scheduled')
                ->inWeek(now())
                ->where('date_time', '>=', now())
                ->whereDoesntHave('designations')
                ->count(),
        ];

        $recentDesignations = Designation::with(['match.homeTeam', 'match.awayTeam', 'match.teams', 'match.venue', 'referee'])
            ->whereHas('match', fn ($q) => $q->inWeek(now()))
            ->orderByDesc('created_at')
            ->limit(10)
            ->get();

        $upcomingMatches = RugbyMatch::with(['homeTeam', 'awayTeam', 'teams', 'venue', 'designations.referee'])
            ->where('status', 'scheduled')
            ->where('date_time', '>=', now())
            ->orderBy('date_time')
            ->limit(5)
            ->get();

        // Le 5 partite più vicine, mostrate per categoria e poi per data
        $upcomingMatches = RugbyMatch::sortByCategory($upcomingMatches);

        $hasMatchesToDesignate = RugbyMatch::hasMatchesNeedingDesignation();

        // Stagione sportiva: da luglio dell'anno in corso (o precedente, se siamo tra gennaio e giugno) a giugno successivo
        $seasonStartYear = now()->month >= 7 ? now()->year : now()->year - 1;
        $seasonStart = Carbon::create($seasonStartYear, 7, 1)->startOfDay();
        $seasonEnd = Carbon::create($seasonStartYear + 1, 6, 30)->endOfDay();
        $seasonLabel = $seasonStartYear.'/'.($seasonStartYear + 1);

        // Ruoli da considerare nelle statistiche di stagione (nessuna selezione valida = solo Arbitro)
        $seasonRoles = array_values(array_intersect(Designation::ROLES, (array) $request->input('season_roles', [])))
            ?: [RugbyMatch::DEFAULT_ROLE];

        // Partite distinte per cui ciascun arbitro è stato designato nella stagione con uno dei ruoli scelti
        // (whereDate: confronto per sola data, più affidabile in SQLite di un confronto diretto su date_time)
        $seasonMatchesByReferee = DB::table('designations')
            ->join('matches', 'matches.id', '=', 'designations.match_id')
            ->where('designations.status', '!=', 'cancelled')
            ->whereIn('designations.role', $seasonRoles)
            ->whereDate('matches.date_time', '>=', $seasonStart->toDateString())
            ->whereDate('matches.date_time', '<=', $seasonEnd->toDateString())
            ->select('designations.referee_id', 'designations.match_id')
            ->get()
            ->groupBy('referee_id')
            ->map(fn ($rows) => $rows->pluck('match_id')->unique()->count());

        $refereeSeasonCounts = Referee::orderBy('name')->get()
            ->map(fn ($referee) => [
                'referee' => $referee,
                'count' => $seasonMatchesByReferee->get($referee->id, 0),
            ])
            ->sortByDesc('count')
            ->values();

        return view('dashboard.private', compact(
            'stats', 'recentDesignations', 'upcomingMatches', 'hasMatchesToDesignate', 'refereeSeasonCounts', 'seasonLabel', 'seasonRoles', 'partiallyAvailableReferees', 'unavailableReferees'
        ));
    }

    /**
     * Disponibilità degli arbitri nella settimana corrente (lunedì–domenica), pensata per le gare del
     * fine settimana: tra chi ha stato "Disponibile", non conta chi è indisponibile sia sabato sia
     * domenica (quindi anche chi lo è tutta la settimana). Ritorna il numero e l'elenco di chi è
     * indisponibile solo sabato o solo domenica (nome + giorni di indisponibilità), da segnalare a parte.
     * L'indisponibilità nei soli giorni feriali non incide.
     */
    private function weekRefereeAvailability(): array
    {
        $weekStart = now()->startOfWeek(Carbon::MONDAY)->startOfDay();
        $weekDays = collect(range(0, 6))->map(fn ($i) => $weekStart->copy()->addDays($i));

        $referees = Referee::where('availability_status', 'available')
            ->where('license_level', '!=', Referee::FUORI_RUOLO)
            ->with(['unavailabilities' => fn ($q) => $q
                ->whereDate('start_date', '<=', $weekDays->last()->toDateString())
                ->whereDate('end_date', '>=', $weekStart->toDateString())])
            ->orderBy('name')
            ->get();

        $available = 0;
        $partial = [];

        foreach ($referees as $referee) {
            $daysOff = $weekDays->filter(fn ($day) => $referee->isUnavailableOn($day));
            $weekendDaysOff = $daysOff->filter(fn ($day) => $day->isWeekend())->count();

            if ($weekendDaysOff === 2) {
                continue;
            }

            $available++;

            if ($weekendDaysOff === 1) {
                $partial[] = [
                    'name' => $referee->name,
                    'days' => $daysOff->map(fn ($day) => $day->locale('it')->isoFormat('ddd D'))->implode(', '),
                ];
            }
        }

        return [$available, $partial];
    }

    /**
     * Arbitri indisponibili in almeno un giorno della settimana corrente (lunedì–domenica), con i periodi
     * di indisponibilità e l'effetto sul fine settimana. In coda chi ha stato generale
     * "Non disponibile" in anagrafica (senza date). Esclusi i Fuori Ruolo, come nel conteggio dei disponibili.
     */
    private function weekUnavailableReferees(): Collection
    {
        $weekStart = now()->startOfWeek(Carbon::MONDAY)->startOfDay();
        $weekDays = collect(range(0, 6))->map(fn ($i) => $weekStart->copy()->addDays($i));

        $withPeriods = Referee::where('license_level', '!=', Referee::FUORI_RUOLO)
            ->whereHas('unavailabilities', fn ($q) => $q
                ->whereDate('start_date', '<=', $weekDays->last()->toDateString())
                ->whereDate('end_date', '>=', $weekStart->toDateString()))
            ->with(['unavailabilities' => fn ($q) => $q
                ->whereDate('start_date', '<=', $weekDays->last()->toDateString())
                ->whereDate('end_date', '>=', $weekStart->toDateString())
                ->orderBy('start_date')])
            ->orderBy('name')
            ->get()
            ->map(function ($referee) use ($weekDays) {
                $daysOff = $weekDays->filter(fn ($day) => $referee->isUnavailableOn($day));
                $saturday = $daysOff->contains(fn ($day) => $day->isSaturday());
                $sunday = $daysOff->contains(fn ($day) => $day->isSunday());

                return [
                    'referee' => $referee,
                    'periods' => $referee->unavailabilities->map(fn ($p) => $p->start_date->isSameDay($p->end_date)
                        ? 'il '.$p->start_date->format('d/m/Y')
                        : 'dal '.$p->start_date->format('d/m/Y').' al '.$p->end_date->format('d/m/Y'))->all(),
                    'weekend' => match (true) {
                        $saturday && $sunday => 'Indisponibile nel fine settimana',
                        $saturday => 'Indisponibile sabato',
                        $sunday => 'Indisponibile domenica',
                        default => null,
                    },
                ];
            });

        $byStatus = Referee::where('availability_status', 'unavailable')
            ->where('license_level', '!=', Referee::FUORI_RUOLO)
            ->whereNotIn('id', $withPeriods->pluck('referee.id'))
            ->orderBy('name')
            ->get()
            ->map(fn ($referee) => [
                'referee' => $referee,
                'periods' => [],
                'weekend' => 'Non disponibile (stato in anagrafica)',
            ]);

        return $withPeriods->concat($byStatus)->values();
    }
}
