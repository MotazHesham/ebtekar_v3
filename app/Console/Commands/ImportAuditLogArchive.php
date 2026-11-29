<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ImportAuditLogArchive extends Command
{
    protected $signature = 'audit-logs:import-archive
                            {path : Absolute or relative path to the audit_logs SQL dump}
                            {--dry-run : Parse and count rows without writing}';

    protected $description = 'Import an audit_logs SQL dump into audit_logs_archive (id becomes original_id).';

    private const STAGING_TABLE = 'audit_logs_import_tmp';

    private const BATCH_SIZE = 500;

    public function handle(): int
    {
        $path = $this->resolvePath($this->argument('path'));
        $dryRun = (bool) $this->option('dry-run');

        if ($path === null) {
            $this->error('File not found or not readable: ' . $this->argument('path'));
            $this->line('Tried:');
            foreach ($this->candidatePaths($this->argument('path')) as $candidate) {
                $this->line('  - ' . $candidate);
            }
            $this->line('Place the dump under storage/app/ then run:');
            $this->line('  php artisan audit-logs:import-archive storage/app/ebtekars_new_log.sql');

            return self::FAILURE;
        }

        $this->info("Using file: {$path}");

        if (! Schema::hasTable('audit_logs_archive')) {
            $this->error('Table audit_logs_archive does not exist. Run migrations first.');

            return self::FAILURE;
        }

        $this->info($dryRun ? 'Dry run — no rows will be written.' : 'Importing into audit_logs_archive…');

        if (! $dryRun) {
            $this->prepareStagingTable();
        }

        $insertedIntoStaging = 0;
        $statements = 0;

        try {
            $handle = fopen($path, 'rb');
            if ($handle === false) {
                $this->error("Unable to open file: {$path}");

                return self::FAILURE;
            }

            $buffer = '';
            while (($line = fgets($handle)) !== false) {
                $trimmed = ltrim($line);

                if ($buffer === '' && ($trimmed === '' || str_starts_with($trimmed, '--') || str_starts_with($trimmed, '/*'))) {
                    continue;
                }

                $buffer .= $line;

                if (! str_ends_with(rtrim($buffer), ';')) {
                    continue;
                }

                $statement = trim($buffer);
                $buffer = '';
                $statements++;

                if (! $this->isAuditLogsInsert($statement)) {
                    continue;
                }

                $rowCount = $this->countInsertRows($statement);

                if ($dryRun) {
                    $insertedIntoStaging += $rowCount;
                    if ($statements % 50 === 0) {
                        $this->line("Parsed ~{$insertedIntoStaging} rows…");
                    }
                    continue;
                }

                $rewritten = $this->rewriteInsertTable($statement);
                DB::unprepared($rewritten);
                $insertedIntoStaging += $rowCount;

                if ($statements % 50 === 0) {
                    $this->line("Loaded ~{$insertedIntoStaging} rows into staging…");
                }
            }

            fclose($handle);

            if ($dryRun) {
                $this->info("Dry run complete. Would import approximately {$insertedIntoStaging} row(s).");

                return self::SUCCESS;
            }

            $moved = $this->copyStagingToArchive();
            $this->info("Imported {$moved} row(s) into audit_logs_archive.");

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('Import failed: ' . $e->getMessage());

            return self::FAILURE;
        } finally {
            if (! $dryRun) {
                Schema::dropIfExists(self::STAGING_TABLE);
            }
        }
    }

    private function prepareStagingTable(): void
    {
        Schema::dropIfExists(self::STAGING_TABLE);

        Schema::create(self::STAGING_TABLE, function ($table) {
            $table->unsignedBigInteger('id')->primary();
            $table->text('description');
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('subject_type')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->text('properties')->nullable();
            $table->string('host', 46)->nullable();
            $table->timestamps();
        });
    }

    private function isAuditLogsInsert(string $statement): bool
    {
        return (bool) preg_match(
            '/^\s*INSERT\s+INTO\s+(?:[`"]?[\w]+[`"]?\.)?[`]?audit_logs[`]?\b/i',
            $statement
        );
    }

    private function rewriteInsertTable(string $statement): string
    {
        return preg_replace(
            '/^(\s*INSERT\s+INTO\s+)(?:[`"]?[\w]+[`"]?\.)?[`]?audit_logs[`]?/i',
            '$1`' . self::STAGING_TABLE . '`',
            $statement,
            1
        );
    }

    private function countInsertRows(string $statement): int
    {
        if (! preg_match('/\bVALUES\b/i', $statement, $match, PREG_OFFSET_CAPTURE)) {
            return 0;
        }

        $valuesPart = substr($statement, $match[0][1] + strlen($match[0][0]));
        $count = 0;
        $depth = 0;
        $inString = false;
        $stringChar = null;
        $len = strlen($valuesPart);

        for ($i = 0; $i < $len; $i++) {
            $char = $valuesPart[$i];

            if ($inString) {
                if ($char === '\\' && $i + 1 < $len) {
                    $i++;
                    continue;
                }
                if ($char === $stringChar) {
                    if ($i + 1 < $len && $valuesPart[$i + 1] === $stringChar) {
                        $i++;
                        continue;
                    }
                    $inString = false;
                    $stringChar = null;
                }
                continue;
            }

            if ($char === "'" || $char === '"') {
                $inString = true;
                $stringChar = $char;
                continue;
            }

            if ($char === '(') {
                if ($depth === 0) {
                    $count++;
                }
                $depth++;
                continue;
            }

            if ($char === ')') {
                $depth = max(0, $depth - 1);
            }
        }

        return $count;
    }

    private function copyStagingToArchive(): int
    {
        $moved = 0;
        $archivedAt = now()->format('Y-m-d H:i:s');

        DB::table(self::STAGING_TABLE)
            ->orderBy('id')
            ->chunkById(self::BATCH_SIZE, function ($rows) use (&$moved, $archivedAt) {
                $payload = [];
                foreach ($rows as $row) {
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
                $moved += count($payload);
                $this->line("Copied {$moved} rows to archive…");
            });

        return $moved;
    }

    private function resolvePath(string $path): ?string
    {
        foreach ($this->candidatePaths($path) as $candidate) {
            if (is_file($candidate) && is_readable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function candidatePaths(string $path): array
    {
        $candidates = [$path];

        if (! $this->isAbsolutePath($path)) {
            $candidates[] = base_path($path);
            $candidates[] = storage_path('app/' . ltrim($path, '/\\'));
            $candidates[] = storage_path('app/' . basename($path));
        }

        return array_values(array_unique($candidates));
    }

    private function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/')
            || (bool) preg_match('/^[A-Za-z]:[\\\\\\/]/', $path);
    }
}
