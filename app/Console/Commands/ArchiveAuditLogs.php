<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ArchiveAuditLogs extends Command
{
    protected $signature = 'audit-logs:archive
                            {--dry-run : Report how many rows would be moved without writing}';

    protected $description = 'Move audit_logs older than 6 months into audit_logs_archive.';

    private const BATCH_SIZE = 500;

    private const RETENTION_MONTHS = 6;

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $cutoff = now()->subMonths(self::RETENTION_MONTHS);

        $total = DB::table('audit_logs')
            ->where('created_at', '<', $cutoff)
            ->count();

        if ($total === 0) {
            $this->info('No audit logs older than ' . self::RETENTION_MONTHS . ' months to archive.');

            return self::SUCCESS;
        }

        if ($dryRun) {
            $this->info("Dry run: would archive {$total} row(s) older than {$cutoff->toDateTimeString()}.");

            return self::SUCCESS;
        }

        $this->info("Archiving {$total} row(s) older than {$cutoff->toDateTimeString()}…");

        $moved = 0;
        $archivedAt = now()->format('Y-m-d H:i:s');

        do {
            $rows = DB::table('audit_logs')
                ->where('created_at', '<', $cutoff)
                ->orderBy('id')
                ->limit(self::BATCH_SIZE)
                ->get();

            if ($rows->isEmpty()) {
                break;
            }

            DB::transaction(function () use ($rows, $archivedAt, &$moved) {
                $payload = [];
                $ids = [];

                foreach ($rows as $row) {
                    $ids[] = $row->id;
                    $payload[] = [
                        'original_id'  => $row->id,
                        'description'  => $row->description,
                        'subject_id'   => $row->subject_id,
                        'subject_type' => $row->subject_type,
                        'user_id'      => $row->user_id,
                        'properties'   => $row->properties,
                        'host'         => $row->host,
                        'created_at'   => $row->created_at,
                        'updated_at'   => $row->updated_at,
                        'archived_at'  => $archivedAt,
                    ];
                }

                DB::table('audit_logs_archive')->insert($payload);
                DB::table('audit_logs')->whereIn('id', $ids)->delete();
                $moved += count($ids);
            });

            $this->line("Moved {$moved} / {$total}…");
        } while ($rows->count() === self::BATCH_SIZE);

        $this->info("Archived {$moved} audit log row(s).");

        return self::SUCCESS;
    }
}
