<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\File;

/**
 * Backups used to be written to the "local" disk, i.e. public/uploads/<name>/,
 * where the web server serves them to anyone who guesses the date-based file
 * name. Each holds a database dump and .env. Move any that exist to the
 * private "backups" disk (storage/app/backups/<name>/), which config/backup.php
 * now uses.
 */
return new class extends Migration
{
    public function up()
    {
        $name = config('backup.backup.name', 'POS');
        $from = public_path('uploads/'.$name);
        $to = storage_path('app/backups/'.$name);

        if (! File::isDirectory($from)) {
            return;
        }

        File::ensureDirectoryExists($to);
        foreach (File::files($from) as $file) {
            if (strtolower($file->getExtension()) === 'zip') {
                File::move($file->getPathname(), $to.'/'.$file->getFilename());
            }
        }

        if (count(File::allFiles($from)) === 0) {
            File::deleteDirectory($from);
        }
    }

    public function down()
    {
        // Intentionally not moved back into a public folder.
    }
};
