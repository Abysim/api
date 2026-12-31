<?php

namespace App\Filament\Logs;

use Saade\FilamentLaravelLog\FilamentLaravelLogPlugin;
use Saade\FilamentLaravelLog\Pages\ViewLog as BaseViewLog;

/**
 * The plugin's Logs page, for files of the log folder only: a path is resolved before it is compared with the folder.
 *
 * It lives outside Filament/Pages: that folder's pages are registered by themselves, and this one comes in through the
 * plugin (AdminPanelProvider).
 */
class ViewLog extends BaseViewLog
{
    protected function fileResidesInLogDirs(string $logFile): bool
    {
        // Resolved, so ".." and symbolic links count as the file they lead to. The page lists files by this same path.
        $file = realpath($logFile);
        if ($file === false || !is_file($file) || str_starts_with(basename($file), '.')) {
            return false;
        }

        foreach (FilamentLaravelLogPlugin::get()->getLogDirs() as $logDir) {
            $dir = realpath($logDir);
            if ($dir !== false && str_starts_with($file, $dir . DIRECTORY_SEPARATOR)) {
                return true;
            }
        }

        return false;
    }
}
