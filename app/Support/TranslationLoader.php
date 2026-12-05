<?php

namespace App\Support;

use Illuminate\Translation\FileLoader;

/**
 * Laravel's loader of translations, but a key that is a whole sentence names no file.
 *
 * A key not in the JSON is looked for as lang/{locale}/{group}.php, the group being all of the key before its first
 * dot. A label already translated and handed to __() again (every form field's label is, AppServiceProvider), a
 * list of names in it, made a file name thousands of characters long: on the server (open_basedir) PHP warned
 * "File name is longer than the maximum allowed path length" and the page failed. No file is named that long:
 * such a key is left as it is, as one not found would be.
 */
class TranslationLoader extends FileLoader
{
    /** Longer than a file's name can be (255 bytes on the server's disks, ".php" taken off). */
    public const MAX_GROUP_BYTES = 250;

    public static function from(FileLoader $loader): self
    {
        $safe = new self($loader->files, $loader->paths());

        foreach ($loader->jsonPaths() as $path) {
            $safe->addJsonPath($path);
        }

        foreach ($loader->namespaces() as $namespace => $hint) {
            $safe->addNamespace($namespace, $hint);
        }

        return $safe;
    }

    public function load($locale, $group, $namespace = null)
    {
        if ($group !== '*' && strlen((string) $group) > self::MAX_GROUP_BYTES) {
            return [];
        }

        return parent::load($locale, $group, $namespace);
    }
}
