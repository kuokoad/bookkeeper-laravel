<?php

declare(strict_types=1);

/*
| The off-site copy (backlog: "Off-site backup copy"): each verified backup
| is also copied to NUNA_BACKUP_OFFSITE_DIR, and preflight says when the
| newest backup is not there. The end-to-end run through nuna:backup is in
| tests/Processes/BackupRestoreTest.
*/

use App\Services\BackupService;
use App\Services\BackupStatusService;
use App\Services\PreflightService;

function backupName(string $stamp): string
{
    return BackupService::FILE_PREFIX.$stamp.BackupService::FILE_SUFFIX;
}

beforeEach(function () {
    $root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'nuna-offsite-'.bin2hex(random_bytes(4));
    $this->local = $root.DIRECTORY_SEPARATOR.'backups';
    $this->offsite = $root.DIRECTORY_SEPARATOR.'usb'.DIRECTORY_SEPARATOR.'NunaBooks';
    $this->root = $root;
    mkdir($this->local, 0775, true);
    $this->backup = $this->local.DIRECTORY_SEPARATOR.backupName('2026-11-30T21-00-00');
    file_put_contents($this->backup, random_bytes(2048));
});

afterEach(function () {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($this->root);
});

it('copies a backup off-site byte for byte, creating the folder, and leaves no partial file', function () {
    $copy = BackupService::copyOffsite($this->backup, $this->offsite);

    expect($copy['path'])->toBe($this->offsite.DIRECTORY_SEPARATOR.basename($this->backup))
        ->and(hash_file('sha256', $copy['path']))->toBe(hash_file('sha256', $this->backup))
        ->and(scandir($this->offsite))->toBe(['.', '..', basename($this->backup)]);
});

it('keeps the newest copies off-site and leaves anything else in the folder alone', function () {
    mkdir($this->offsite, 0775, true);
    foreach (['2026-11-27T21-00-00', '2026-11-28T21-00-00', '2026-11-29T21-00-00'] as $old) {
        file_put_contents($this->offsite.DIRECTORY_SEPARATOR.backupName($old), 'old');
    }
    file_put_contents($this->offsite.DIRECTORY_SEPARATOR.'notes.txt', 'mine');

    $copy = BackupService::copyOffsite($this->backup, $this->offsite, 2);

    expect($copy['removed'])->toBe([backupName('2026-11-27T21-00-00'), backupName('2026-11-28T21-00-00')])
        ->and(BackupService::existingBackups($this->offsite))->toBe([backupName('2026-11-29T21-00-00'), basename($this->backup)])
        ->and(file_exists($this->offsite.DIRECTORY_SEPARATOR.'notes.txt'))->toBeTrue();
});

it('refuses an off-site folder that is the backups folder itself, trimming nothing', function () {
    file_put_contents($this->local.DIRECTORY_SEPARATOR.backupName('2026-11-29T21-00-00'), 'old');

    expect(fn () => BackupService::copyOffsite($this->backup, $this->local, 1))->toThrow(RuntimeException::class, 'is the backups folder itself');
    expect(BackupService::existingBackups($this->local))->toHaveCount(2);
});

it('says so when the off-site folder cannot be made, as when the drive is not plugged in', function () {
    // A file where the folder should be: mkdir fails as it does on a missing drive letter.
    file_put_contents($this->root.DIRECTORY_SEPARATOR.'usb', 'not a folder');

    expect(fn () => BackupService::copyOffsite($this->backup, $this->offsite))->toThrow(RuntimeException::class, 'Is the drive plugged in');
});

it('tells preflight whether the newest backup is off this computer', function () {
    expect(BackupStatusService::offsite('', $this->local)['state'])->toBe('off')
        ->and(BackupStatusService::offsite($this->offsite, $this->root.DIRECTORY_SEPARATOR.'empty')['state'])->toBe('nothing')
        ->and(BackupStatusService::offsite($this->offsite, $this->local))->toBe(['state' => 'behind', 'detail' => 'The newest backup, '.basename($this->backup).", is not in {$this->offsite} (nothing there yet). Is the drive plugged in and the folder still there? The next backup tries again."]);

    BackupService::copyOffsite($this->backup, $this->offsite);
    expect(BackupStatusService::offsite($this->offsite, $this->local)['state'])->toBe('current');

    // A newer backup that did not make it across: behind again, naming what is there.
    file_put_contents($this->local.DIRECTORY_SEPARATOR.backupName('2026-12-01T21-00-00'), 'newer');
    expect(BackupStatusService::offsite($this->offsite, $this->local)['detail'])->toContain('the newest there is '.basename($this->backup));
});

it('warns in preflight until the newest backup is copied off-site', function () {
    $check = fn (): array => collect(PreflightService::run())->firstWhere('name', 'Backups are copied off this computer');
    config(['nuna.backup.dir' => $this->local, 'nuna.backup.offsite_dir' => null]);
    expect($check()['status'])->toBe('warn');

    config(['nuna.backup.offsite_dir' => $this->offsite]);
    expect($check()['status'])->toBe('warn');
    BackupService::copyOffsite($this->backup, $this->offsite);
    expect($check())->toBe(['name' => 'Backups are copied off this computer', 'status' => 'pass', 'detail' => "The newest backup is also in {$this->offsite}."]);
});
