<?php

namespace App\Console\Commands;

use App\Models\Agency;
use App\Services\SuggestionOutcomes;
use Illuminate\Console\Command;

/** How well the ticket form's suggestions and drafts are doing, agency by agency: read this before automating more. */
class SuggestionReport extends Command
{
    protected $signature = 'suggestions:report';

    protected $description = 'Show how often agencies take the first suggested project and keep drafts as written';

    public function handle(SuggestionOutcomes $outcomes): int
    {
        $rows = [];
        foreach (Agency::query()->orderBy('name')->get(['id', 'name']) as $agency) {
            $record = $outcomes->record($agency->id);
            ['projects' => $p, 'drafts' => $d] = $record;
            if ($p['decided'] === 0 && $d['used'] === 0) {
                continue;
            }
            $changed = collect($d['changed'])->filter()->map(fn (int $n, string $part): string => "{$part} {$n}")->implode(', ');
            $rows[] = [
                $agency->name,
                $p['decided'] === 0 ? '-' : "{$p['accepted']} of {$p['decided']} (".round($p['accepted'] / $p['decided'] * 100).'%)',
                $d['used'] === 0 ? '-' : "{$d['unchanged']} of {$d['used']}",
                $changed === '' ? '-' : $changed,
            ];
        }
        if ($rows === []) {
            $this->info('Nothing to report yet: no ticket has been made after a suggestion or a draft.');

            return self::SUCCESS;
        }
        $this->table(['Agency', 'First suggestion taken', 'Drafts used unchanged', 'Draft parts changed'], $rows);

        return self::SUCCESS;
    }
}
