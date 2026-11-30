<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\Tx;
use App\Domain\Accounting\ChartOfAccounts;
use App\Domain\Errors\ValidationError;
use App\Domain\Money;
use App\Enums\AuditAction;
use App\Services\Reporting\BalancesService;
use App\Services\Reporting\LedgerService;
use App\Support\Clock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Throwable;

/**
 * Verified backups and guarded restores of the MySQL database (PLAN 6.2),
 * replacing the old db/backup.ts and db/restore.ts, which copied one SQLite
 * file.
 *
 * A backup is `mysqldump --single-transaction` (a consistent snapshot while
 * the shop trades), gzipped. It counts only once it has been restored into a
 * scratch database and found sound there: every entry and the trial balance
 * balance, receivables and payables equal their control accounts, every
 * product's stock replays to its cached figures and the stock ledger equals
 * GL 1200, every unit belongs to a batch, an owner can sign in; and its
 * triggers, insert-only row counts and trial balance match the live books.
 * A copy that fails is deleted and the backup fails loudly. Old copies are
 * trimmed only after a verified one exists.
 *
 * Scratch databases are named `<database>_scratch_<random>` and dropped
 * afterwards; the app's MySQL user needs rights on that pattern (the
 * installer grants them).
 */
final class BackupService
{
    public const FILE_PREFIX = 'nunabooks-';

    public const FILE_SUFFIX = '.sql.gz';

    /** Tables whose rows are never deleted, so the copy's highest id fixes how many the books held at the snapshot. */
    private const INSERT_ONLY_TABLES = ['audit_logs', 'journal_entries', 'journal_lines'];

    private const MISMATCH = 'the copy does not match the books it was taken from: ';

    /**
     * @return array{path: string, bytes: int, entries: int, removed: list<string>}
     */
    public static function createBackup(?string $directory = null, ?int $keep = null, ?Carbon $now = null, string $label = ''): array
    {
        $keep ??= (int) config('nuna.backup.keep', 14);
        $directory ??= (string) config('nuna.backup.dir');
        if ($keep < 1) {
            throw new ValidationError('--keep must be at least 1: a backup command that keeps nothing is a delete command.');
        }
        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException("Could not create the backup folder {$directory}.");
        }

        self::sweepLeftovers();
        $target = self::targetPath($directory, $now, $label);
        $source = self::connectionConfig();
        // A mismatch can be a sale committing across the snapshot edge; a second dump settles it.
        for ($attempt = 1; ; $attempt++) {
            try {
                self::dump($source, $target);
                $entries = self::withScratchCopy($target, function () use ($source): int {
                    $entries = self::assertSound();
                    self::assertMatches($source['database']);

                    return $entries;
                });
                break;
            } catch (Throwable $e) {
                // A file that failed must not sit in the folder looking like a safety net.
                if (file_exists($target)) {
                    @unlink($target);
                }
                if ($attempt === 1 && str_contains($e->getMessage(), self::MISMATCH)) {
                    continue;
                }
                throw new RuntimeException('Backup verification FAILED and the file was discarded: '.$e->getMessage(), 0, $e);
            }
        }

        // Trim only now, so a failure never leaves fewer backups than there were.
        $all = self::existingBackups($directory);
        $removed = [];
        foreach (array_slice($all, 0, max(0, count($all) - $keep)) as $name) {
            unlink($directory.DIRECTORY_SEPARATOR.$name);
            $removed[] = $name;
        }

        return ['path' => $target, 'bytes' => (int) filesize($target), 'entries' => $entries, 'removed' => $removed];
    }

    /**
     * The audit row the backup status reads. A failure to write it must not
     * fail the backup: the verified file is what matters. False when it
     * failed, so the caller can say the backup status will not show it.
     */
    public static function recordBackupTaken(int $entries, ?Actor $actor = null, string $how = 'from the command line'): bool
    {
        try {
            Tx::run(fn () => AuditService::write(AuditAction::Create, 'backup', "Backup taken {$how} ({$entries} journal entries, verified)", null, $actor));

            return true;
        } catch (Throwable $e) {
            Log::warning('A backup was taken but could not be recorded, so the backup status will not show it: '.$e->getMessage());

            return false;
        }
    }

    /**
     * Restores the live database from a backup file. A safety backup of the
     * live books is taken first and must be complete (the dump finished and
     * every byte reached the .gz), though its books are not checked for
     * soundness, since they may be what is being replaced; the file is then
     * verified in a scratch database; only then is the live database
     * emptied and loaded, and checked again. If that load or check fails, the
     * safety backup is loaded straight back and checked before the failure is
     * reported (D18), so the shop is never left on an empty or partial
     * database without being told so in capitals.
     *
     * @return array{entries: int, safetyBackup: ?string}
     */
    public static function restore(string $file, ?string $safetyDirectory = null): array
    {
        if (! is_file($file)) {
            throw new RuntimeException("There is no backup at {$file}.");
        }

        // Restoring is done in a hurry; restoring the wrong file must not lose the shop.
        // An empty database (a new PC after a disk failure) has nothing to keep.
        // Complete, or dump() throws and nothing is dropped; not checked for soundness: those books may be the broken thing.
        // Taken before the file is loaded anywhere: the scratch load runs with rights on the live
        // database, and a tampered file can name it outright (see load()).
        $live = self::connectionConfig();
        $hasTables = DB::selectOne('SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->n > 0;
        $safety = null;
        if ($hasTables) {
            $safetyDirectory ??= (string) config('nuna.backup.dir');
            if (! is_dir($safetyDirectory) && ! mkdir($safetyDirectory, 0775, true) && ! is_dir($safetyDirectory)) {
                throw new RuntimeException("Could not create the backup folder {$safetyDirectory}.");
            }
            $safety = self::targetPath($safetyDirectory, null, '-before-restore');
            self::dump($live, $safety);
        }

        try {
            [$entries, $triggers] = self::withScratchCopy($file, fn (): array => [self::assertSound(), self::triggers((string) DB::getDatabaseName())]);
        } catch (Throwable $e) {
            // Not "nothing was changed" once there are books: a tampered file can write to them while it is being checked.
            throw new RuntimeException($safety === null
                ? 'That backup cannot be used, so nothing was changed: '.$e->getMessage()
                : 'That backup cannot be used, so the books were not replaced: '.$e->getMessage().". A copy of the books as they were before the file was read is at {$safety}; delete it once you have seen that today's figures are as you left them.", 0, $e);
        }

        $database = $live['database'];
        $liveTriggers = self::triggers($database);
        try {
            self::replaceWith($live, $file, $triggers, 'the backup');
            self::assertSound();
        } catch (Throwable $e) {
            $failure = 'The restore did not complete: '.$e->getMessage().'.';
            if ($safety === null) {
                // Nothing to put back, but a half-loaded database must not look like books.
                DB::statement("DROP DATABASE IF EXISTS `{$database}`");
                DB::statement("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin");
                DB::purge();
                throw new RuntimeException("{$failure} The database was empty before; it has been left empty.", 0, $e);
            }
            try {
                self::replaceWith($live, $safety, $liveTriggers, 'the safety copy');
            } catch (Throwable $back) {
                throw new RuntimeException("{$failure} PUTTING THE LIVE BOOKS BACK FROM {$safety} ALSO FAILED: {$back->getMessage()}. THE DATABASE MAY BE EMPTY OR PARTIAL. Do not trade: restore {$safety} again (or the backup {$file}) once the cause is fixed.", 0, $e);
            }
            // The books replaced may have been the broken thing, so a failed check here is reported, not a failed put-back.
            try {
                self::assertSound();
                $checked = 'and checked; nothing was lost.';
            } catch (Throwable $unsound) {
                $checked = 'as they were, but they fail the checks: '.$unsound->getMessage().'.';
            }
            throw new RuntimeException("{$failure} The live books were put back from {$safety} {$checked}", 0, $e);
        }

        return ['entries' => $entries, 'safetyBackup' => $safety];
    }

    /**
     * Copies a verified backup to the off-site folder, proves the copy is
     * byte for byte the same, then keeps the newest `keep` there. Written
     * under a temporary name and renamed, so a sync client never uploads
     * half a file and a failed copy never looks like a backup.
     *
     * @return array{path: string, removed: list<string>}
     */
    public static function copyOffsite(string $backup, string $directory, ?int $keep = null, ?string $localDirectory = null): array
    {
        $keep ??= (int) config('nuna.backup.keep', 14);
        $localDirectory ??= dirname($backup);
        if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException("Could not open or create the off-site folder {$directory}. Is the drive plugged in, or the folder still there?");
        }
        if (realpath($directory) === realpath($localDirectory)) {
            throw new RuntimeException("The off-site folder {$directory} is the backups folder itself, so it is not a second copy. Set NUNA_BACKUP_OFFSITE_DIR to a folder on another drive or a synced folder.");
        }

        $target = $directory.DIRECTORY_SEPARATOR.basename($backup);
        $partial = $target.'.partial';
        try {
            if (! @copy($backup, $partial)) {
                throw new RuntimeException("Could not write to the off-site folder {$directory}. Is it full, or read-only?");
            }
            if (hash_file('sha256', $partial) !== hash_file('sha256', $backup)) {
                throw new RuntimeException("The copy in {$directory} does not match the backup, so it was discarded.");
            }
            if (! @rename($partial, $target)) {
                throw new RuntimeException("Could not finish the copy in {$directory}.");
            }
        } finally {
            if (file_exists($partial)) {
                @unlink($partial);
            }
        }

        $all = self::existingBackups($directory);
        $removed = [];
        foreach (array_slice($all, 0, max(0, count($all) - $keep)) as $name) {
            @unlink($directory.DIRECTORY_SEPARATOR.$name);
            $removed[] = $name;
        }

        return ['path' => $target, 'removed' => $removed];
    }

    /** Oldest first: the names sort by time as plain text. */
    public static function existingBackups(string $directory): array
    {
        if (! is_dir($directory)) {
            return [];
        }
        $names = array_values(array_filter(scandir($directory) ?: [], fn (string $n): bool => str_starts_with($n, self::FILE_PREFIX) && str_ends_with($n, self::FILE_SUFFIX)));
        sort($names, SORT_STRING);

        return $names;
    }

    /** mysqldump.exe or mysql.exe: NUNA_MYSQL_BIN, else the newest Laragon MySQL, else the PATH. */
    public static function binary(string $tool): string
    {
        $exe = PHP_OS_FAMILY === 'Windows' ? "{$tool}.exe" : $tool;
        $configured = config('nuna.mysql_bin');
        if (is_string($configured) && $configured !== '') {
            return rtrim($configured, '\\/').DIRECTORY_SEPARATOR.$exe;
        }
        $found = glob('C:/laragon/bin/mysql/*/bin/'.$exe) ?: [];
        natsort($found);

        return $found === [] ? $tool : (string) end($found);
    }

    // --- the parts ----------------------------------------------------------

    private static function targetPath(string $directory, ?Carbon $now, string $label): string
    {
        $stamp = ($now ?? Clock::now())->copy()->setTimezone((string) config('nuna.business_timezone'))->format('Y-m-d\TH-i-s');
        $target = $directory.DIRECTORY_SEPARATOR.self::FILE_PREFIX.$stamp.$label.self::FILE_SUFFIX;
        if (file_exists($target)) {
            throw new RuntimeException("A backup already exists at {$target}. Refusing to overwrite it.");
        }

        return $target;
    }

    /** @return list<string> every trigger of a schema, as name, event, table and body */
    private static function triggers(string $schema): array
    {
        return array_map(fn (object $r): string => "{$r->n}|{$r->e}|{$r->t}|{$r->a}", DB::select(
            'SELECT TRIGGER_NAME AS n, EVENT_MANIPULATION AS e, EVENT_OBJECT_TABLE AS t, ACTION_STATEMENT AS a
             FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ? ORDER BY TRIGGER_NAME',
            [$schema],
        ));
    }

    private static function dump(array $c, string $target): void
    {
        $sql = $target.'.part';
        try {
            self::withOptionsFile($c, true, function (string $options) use ($c, $sql): void {
                $result = Process::timeout(3600)->run([
                    self::binary('mysqldump'), "--defaults-extra-file={$options}",
                    '--single-transaction', '--quick', '--triggers', '--hex-blob', '--no-tablespaces',
                    '--set-gtid-purged=OFF', '--default-character-set=utf8mb4', "--result-file={$sql}", $c['database'],
                ]);
                if (! $result->successful()) {
                    throw new RuntimeException('mysqldump failed: '.trim($result->errorOutput()));
                }
            });
        } catch (Throwable $e) {
            @unlink($sql);
            throw $e;
        }

        // Gzip, and drop each trigger's DEFINER so the copy loads under whichever user restores it.
        $in = fopen($sql, 'rb');
        $out = gzopen($target, 'wb6');
        $complete = false;
        $written = true;
        try {
            while (($line = fgets($in)) !== false) {
                if (str_starts_with($line, '/*!50003 CREATE*/ /*!50017 DEFINER=')) {
                    $line = (string) preg_replace('/^\/\*!50003 CREATE\*\/ \/\*!50017 DEFINER=`[^`]*`@`[^`]*`\*\//', '/*!50003 CREATE*/', $line);
                }
                // mysqldump's last line: a dump without it stopped part way.
                $complete = $complete || str_starts_with($line, '-- Dump completed');
                $written = $written && gzwrite($out, $line) === strlen($line);
            }
        } finally {
            fclose($in);
            $written = gzclose($out) && $written;
            unlink($sql);
        }
        if (! $complete || ! $written) {
            @unlink($target);
            throw new RuntimeException($complete ? "could not write all of {$target} (is the disk full?)" : 'mysqldump stopped before the end of the dump (no "-- Dump completed" line)');
        }
    }

    /**
     * Empties the live database, loads the file into it, and checks its triggers.
     *
     * @param  list<string>  $triggers  what the triggers must be once loaded
     */
    private static function replaceWith(array $live, string $file, array $triggers, string $what): void
    {
        $database = $live['database'];
        DB::statement("DROP DATABASE IF EXISTS `{$database}`");
        DB::statement("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin");
        DB::purge();
        self::load($live, $file, $database);
        DB::purge();
        if (self::triggers($database) !== $triggers) {
            throw new RuntimeException("the triggers that guard the books did not load as they are in {$what}");
        }
    }

    /**
     * Pipes the gzipped dump into the mysql client. `--one-database` only skips
     * statements after a stray USE of another database; a fully qualified
     * statement (`db.table`) in a tampered dump would still run. Our own dumps
     * contain no USE.
     */
    private static function load(array $c, string $file, string $database): void
    {
        self::withOptionsFile($c, false, function (string $options) use ($file, $database): void {
            $input = fopen('compress.zlib://'.$file, 'rb');
            try {
                $result = Process::timeout(3600)->input($input)->run([self::binary('mysql'), "--defaults-extra-file={$options}", '--default-character-set=utf8mb4', '--one-database', $database]);
            } finally {
                fclose($input);
            }
            if (! $result->successful()) {
                throw new RuntimeException('the mysql client could not load the backup: '.trim($result->errorOutput()));
            }
        });
    }

    /**
     * @template T
     *
     * @param  callable(): T  $check  run with the default connection pointed at the copy
     * @return T
     */
    /**
     * What a backup killed part-way left behind (the web server cutting off a
     * long download, the PC switched off during the evening backup): a scratch
     * copy of the whole books, and a MySQL options file holding the password.
     * Cleanup runs in `finally`, which a killed process never reaches, so each
     * backup clears what is over $minutes old first. A backup running at the
     * same moment is younger than that, and only this database's copies count.
     */
    public static function sweepLeftovers(int $minutes = 60): void
    {
        $prefix = self::scratchPrefix(self::connectionConfig()['database']);
        $cutoff = time() - $minutes * 60;
        // By name, not through its tables: a backup killed before its first table loaded leaves a copy with none.
        $copies = DB::table('information_schema.SCHEMATA')->where('SCHEMA_NAME', 'like', str_replace('_', '\\_', $prefix).'%')->pluck('SCHEMA_NAME');
        foreach ($copies as $schema) {
            $schema = (string) $schema;
            $made = self::scratchMadeAt(substr($schema, strlen($prefix)));
            if ($made === null) {
                // Named before the time went into the name: as old as its newest table; with none, a leftover.
                $newest = DB::table('information_schema.TABLES')->where('TABLE_SCHEMA', $schema)
                    ->selectRaw('UNIX_TIMESTAMP(MAX(GREATEST(CREATE_TIME, COALESCE(UPDATE_TIME, CREATE_TIME)))) AS at')->value('at');
                $made = $newest === null ? 0 : (int) $newest;
            }
            if ($made < $cutoff) {
                DB::statement('DROP DATABASE IF EXISTS `'.str_replace('`', '', $schema).'`');
            }
        }
        foreach (glob(sys_get_temp_dir().DIRECTORY_SEPARATOR.'nuna-my-*.cnf') ?: [] as $file) {
            if (filemtime($file) < time() - $minutes * 60) {
                @unlink($file);
            }
        }
    }

    private static function scratchPrefix(string $database): string
    {
        return substr($database, 0, 40).'_scratch_';
    }

    /**
     * After the prefix: when it was made, as six base-36 digits of the Unix time (a date-time would
     * not fit MySQL's 64-character name), then 4 random hex digits. Null for a name without them.
     */
    private static function scratchMadeAt(string $suffix): ?int
    {
        return preg_match('/^([0-9a-z]{6})[0-9a-f]{4}$/D', $suffix, $m) === 1 ? (int) base_convert($m[1], 36, 10) : null;
    }

    private static function withScratchCopy(string $file, callable $check): mixed
    {
        $c = self::connectionConfig();
        $scratch = self::scratchPrefix($c['database']).str_pad(base_convert((string) time(), 10, 36), 6, '0', STR_PAD_LEFT).bin2hex(random_bytes(2));
        DB::statement("CREATE DATABASE `{$scratch}` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin");
        $previous = DB::getDefaultConnection();
        try {
            self::load($c, $file, $scratch);
            config(['database.connections.nuna_scratch' => array_merge(config("database.connections.{$previous}"), ['database' => $scratch])]);
            DB::purge('nuna_scratch');
            DB::setDefaultConnection('nuna_scratch');

            return $check();
        } finally {
            DB::setDefaultConnection($previous);
            DB::purge('nuna_scratch');
            DB::statement("DROP DATABASE IF EXISTS `{$scratch}`");
        }
    }

    /**
     * The books in the current default connection are usable. Returns the
     * number of journal entries.
     */
    private static function assertSound(): int
    {
        $problems = [];
        $books = LedgerService::checkBooksIntegrity();
        if (! $books['trialBalanced']) {
            $problems[] = 'the books do not balance: debits '.Money::toDecimalString($books['totalDebit']).' vs credits '.Money::toDecimalString($books['totalCredit']);
        }
        if ($books['unbalancedEntries'] !== []) {
            $problems[] = count($books['unbalancedEntries']).' journal entr'.(count($books['unbalancedEntries']) === 1 ? 'y does' : 'ies do').' not balance';
        }
        if (! $books['receivablesMatch']) {
            $problems[] = 'receivables do not equal their control account';
        }
        if (! $books['payablesMatch']) {
            $problems[] = 'payables do not equal their control account';
        }
        $drifted = array_filter(InventoryService::verifyAllStock(), fn (array $p): bool => ! $p['ok']);
        if ($drifted !== []) {
            $problems[] = count($drifted).' product(s) disagree with their stock history';
        }
        $ledgerValue = InventoryService::getInventoryValueFromLedger();
        $glValue = BalancesService::getAccountBalanceByCode(ChartOfAccounts::INVENTORY);
        if ($ledgerValue !== $glValue) {
            $problems[] = 'the stock ledger ('.Money::toDecimalString($ledgerValue).') does not equal GL 1200 ('.Money::toDecimalString($glValue).')';
        }
        $uncovered = array_filter(InventoryService::verifyBatchCoverage(), fn (array $p): bool => ! $p['ok']);
        if ($uncovered !== []) {
            $problems[] = count($uncovered).' product(s) hold stock no batch owns';
        }
        if (! DB::table('users')->where('role', 'OWNER')->where('is_active', true)->exists()) {
            $problems[] = 'no active owner could sign in';
        }
        if ($problems !== []) {
            throw new RuntimeException(implode('; ', $problems));
        }

        return DB::table('journal_entries')->count();
    }

    /**
     * The copy (the default connection) holds what the live database held
     * when the dump began: the same triggers; for the tables nothing ever
     * deletes from, as many rows up to the copy's highest id; and per account
     * the same totals over the entries the copy holds. Other tables lose rows
     * while the shop trades (a quotation line removed, a product deleted), so
     * their counts would read as a false mismatch and are not compared.
     */
    private static function assertMatches(string $liveDatabase): void
    {
        $problems = [];
        if (self::triggers((string) DB::getDatabaseName()) !== self::triggers($liveDatabase)) {
            $problems[] = 'the triggers differ';
        }
        foreach (self::INSERT_ONLY_TABLES as $table) {
            $maxId = (int) DB::table($table)->max('id');
            $inCopy = DB::table($table)->count();
            $inLive = DB::table(DB::raw("`{$liveDatabase}`.`{$table}`"))->where('id', '<=', $maxId)->count();
            if ($inCopy !== $inLive) {
                $problems[] = "{$table}: {$inCopy} row(s) in the copy, {$inLive} in the books";
            }
        }

        $maxEntry = (int) DB::table('journal_entries')->max('id');
        $sums = fn (string $schema): array => array_map(fn (object $r): string => "{$r->code}:{$r->d}:{$r->c}", DB::select(
            "SELECT a.code, SUM(l.debit_minor) AS d, SUM(l.credit_minor) AS c
             FROM `{$schema}`.journal_lines l JOIN `{$schema}`.accounts a ON a.id = l.account_id
             WHERE l.entry_id <= ? GROUP BY a.code ORDER BY a.code",
            [$maxEntry],
        ));
        if ($sums((string) DB::getDatabaseName()) !== $sums($liveDatabase)) {
            $problems[] = 'the trial balance of the copy differs from the books';
        }
        if ($problems !== []) {
            throw new RuntimeException(self::MISMATCH.implode('; ', $problems));
        }
    }

    /** @return array{host: string, port: string, database: string, username: string, password: string} */
    private static function connectionConfig(): array
    {
        $c = config('database.connections.'.DB::getDefaultConnection());

        return [
            'host' => (string) $c['host'], 'port' => (string) $c['port'], 'database' => (string) $c['database'],
            'username' => (string) $c['username'], 'password' => (string) $c['password'],
        ];
    }

    /**
     * Credentials go in a throwaway option file, never on a command line
     * another user can read. The dump may use a separate dump-only MySQL user
     * (NUNA_BACKUP_DB_USERNAME); loading always uses the app's own.
     */
    private static function withOptionsFile(array $c, bool $forDump, callable $work): void
    {
        $dumpUser = $forDump ? config('nuna.backup.db_username') : null;
        $user = (string) ($dumpUser ?? $c['username']);
        $password = (string) ($dumpUser === null ? $c['password'] : config('nuna.backup.db_password'));
        $quote = fn (string $v): string => '"'.addcslashes($v, '\\"').'"';
        // Named by us, not tempnam (which keeps only 3 letters of the prefix on Windows), so sweepLeftovers can find it.
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'nuna-my-'.bin2hex(random_bytes(8)).'.cnf';
        touch($path);
        chmod($path, 0600);
        file_put_contents($path, "[client]\nhost={$quote($c['host'])}\nport={$c['port']}\nuser={$quote($user)}\npassword={$quote($password)}\n");
        try {
            $work($path);
        } finally {
            @unlink($path);
        }
    }
}
