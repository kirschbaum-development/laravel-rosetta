<?php

namespace App\Http\Controllers;

use App\Jobs\FindDuplicateContacts;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class DuplicatesController extends Controller
{
    private const THRESHOLD = 0.93;

    public function index(): View
    {
        return view('duplicates', [
            'contacts' => DB::connection('crm')->table('contacts')->count(),
            'threshold' => self::THRESHOLD,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $engine = $request->validate(['engine' => 'required|string|in:php,go,rust'])['engine'];
        $runId = DB::connection('crm')->table('dedupe_runs')->insertGetId([
            'engine' => $engine,
            'status' => 'queued',
            'threshold' => self::THRESHOLD,
            'queued_at' => now(),
        ]);

        FindDuplicateContacts::dispatch($runId)->onQueue($engine);

        return back();
    }

    public function clear(): RedirectResponse
    {
        DB::connection('crm')->statement('TRUNCATE dedupe_runs, duplicate_pairs RESTART IDENTITY');

        return back();
    }

    /**
     * The runs and a sample of the latest run's fuzzy matches, polled by the page.
     */
    public function state(): JsonResponse
    {
        $db = DB::connection('crm');
        $runs = $db->table('dedupe_runs')->orderByDesc('id')->limit(12)->get();
        $latest = $runs->firstWhere('status', 'finished');

        // The closest non-identical match for each first letter: typos.
        $samples = $latest === null ? [] : $db->select(<<<'SQL'
            select * from (
                select distinct on (substr(a.normalized_name, 1, 1))
                    p.score, a.id as a_id, a.first_name as a_first, a.last_name as a_last, a.email as a_email,
                    b.id as b_id, b.first_name as b_first, b.last_name as b_last, b.email as b_email
                from duplicate_pairs p
                join contacts a on a.id = p.contact_id
                join contacts b on b.id = p.duplicate_id
                where p.dedupe_run_id = ? and p.score < 1 and a.normalized_name <> b.normalized_name
                order by substr(a.normalized_name, 1, 1), p.score desc, p.id
            ) closest
            order by score desc, a_id
            limit 6
            SQL, [$latest->id]);

        return response()->json([
            'now' => now()->getTimestampMs(),
            'latest' => $latest?->id,
            'runs' => $runs->map(fn ($run) => [
                'id' => $run->id,
                'engine' => $run->engine,
                'status' => $run->status,
                'contacts' => $run->contacts,
                'compared' => $run->compared,
                'duplicates' => $run->duplicates,
                'checksum' => $run->checksum,
                'load_ms' => $run->load_ms,
                'compute_ms' => $run->compute_ms,
                'write_ms' => $run->write_ms,
                'error' => $run->error,
                'queued_at' => $this->ms($run->queued_at),
                'started_at' => $this->ms($run->started_at),
                'finished_at' => $this->ms($run->finished_at),
            ]),
            'samples' => $samples,
        ]);
    }

    private function ms(?string $time): ?int
    {
        return $time === null ? null : CarbonImmutable::parse($time, 'UTC')->getTimestampMs();
    }
}
