<?php
declare(strict_types=1);

use FileMagician\Modules\MediaLibrary\Services\MediaFile;
use FileMagician\Modules\MediaLibrary\Services\MediaLibrary;

/** Ship only media from the trusted source tree, preserving category directories. */
function starterMedia(): array
{
    $base = getcwd() . '/library/builtin';
    if (realpath($base) !== $base) throw new RuntimeException('Missing starter library.');
    $files = [];
    $folders = new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS),
        static fn(SplFileInfo $file) => !str_starts_with($file->getFilename(), '.')
    );
    foreach (new RecursiveIteratorIterator($folders) as $file) {
        $relative = substr($file->getPathname(), strlen($base) + 1);
        $ext = strtolower($file->getExtension());
        if (!isset(MediaFile::TYPES[$ext])) continue;
        if ($file->getRealPath() !== $file->getPathname() || !$file->isFile() || $file->isLink()
            || !MediaLibrary::validPath($relative)
            || !MediaFile::inspect($file->getPathname(), $ext, installation:true)) {
            throw new RuntimeException("Invalid starter media: $relative");
        }
        $files[] = 'library/builtin/' . $relative;
    }
    sort($files, SORT_STRING);
    return $files;
}
