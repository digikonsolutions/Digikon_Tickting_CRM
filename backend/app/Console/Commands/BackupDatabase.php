<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use RuntimeException;
use Symfony\Component\Process\Process;

/** A compressed copy of the database, and the removal of old ones. Uploaded files are not included. */
class BackupDatabase extends Command
{
    protected $signature = 'backup:database';

    protected $description = 'Write a compressed copy of the database and delete copies past their keeping time';

    public function handle(): int
    {
        $name = (string) config('database.default');
        $db = config("database.connections.{$name}");
        $folder = (string) config('operations.backup.path');
        if (! is_dir($folder) && ! mkdir($folder, 0700, true) && ! is_dir($folder)) {
            throw new RuntimeException('The backup folder cannot be made.');
        }
        $plain = $folder.DIRECTORY_SEPARATOR.'db-'.now()->format('Ymd-His').'.sql';

        try {
            if ($db['driver'] === 'sqlite') {
                if (! is_file($db['database']) || ! copy($db['database'], $plain)) {
                    throw new RuntimeException('The database file could not be copied.');
                }
            } elseif (in_array($db['driver'], ['mysql', 'mariadb'], true)) {
                // The password goes in the environment, so it never shows in the list of running programs.
                $dump = new Process([
                    (string) config('operations.backup.mysqldump'), '--single-transaction', '--quick', '--no-tablespaces',
                    '--host='.$db['host'], '--port='.$db['port'], '--user='.$db['username'], '--result-file='.$plain, $db['database'],
                ], null, ['MYSQL_PWD' => (string) $db['password']], null, 900);
                $dump->run();
                if (! $dump->isSuccessful()) {
                    throw new RuntimeException('mysqldump failed: '.trim($dump->getErrorOutput()));
                }
            } else {
                throw new RuntimeException("Backups are not set up for the {$db['driver']} database.");
            }
            if (! is_file($plain) || filesize($plain) === 0) {
                throw new RuntimeException('The backup came out empty.');
            }
            $this->compress($plain, $plain.'.gz');
        } finally {
            if (is_file($plain)) {
                unlink($plain);
            }
        }

        $removed = $this->prune($folder);
        $this->info('Saved '.basename($plain).".gz. Old copies removed: {$removed}");

        return self::SUCCESS;
    }

    private function compress(string $from, string $to): void
    {
        $in = fopen($from, 'rb');
        $out = gzopen($to, 'wb6');
        if ($in === false || $out === false) {
            throw new RuntimeException('The backup could not be compressed.');
        }
        while (! feof($in)) {
            gzwrite($out, (string) fread($in, 1 << 20));
        }
        fclose($in);
        gzclose($out);
    }

    private function prune(string $folder): int
    {
        $oldest = now()->subDays(max(1, (int) config('operations.backup.keep_days')))->getTimestamp();
        $removed = 0;
        foreach (glob($folder.DIRECTORY_SEPARATOR.'db-*.sql.gz') ?: [] as $file) {
            if (filemtime($file) < $oldest) {
                unlink($file);
                $removed++;
            }
        }

        return $removed;
    }
}
