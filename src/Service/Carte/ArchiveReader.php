<?php

namespace App\Service\Carte;

/**
 * Lit une archive (.tar, .tar.bz2, .tar.gz ou .zip) et retourne ses fichiers à plat :
 * [nom_de_base => contenu].
 */
class ArchiveReader
{
    public static function extract(string $path): array
    {
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new \RuntimeException('Lecture du fichier impossible');
        }

        if (str_starts_with($raw, 'PK')) {
            return self::extractZip($path);
        }

        if (str_starts_with($raw, 'BZh')) {
            $raw = bzdecompress($raw);
            if (!is_string($raw)) {
                throw new \RuntimeException('Archive bzip2 invalide');
            }
        } elseif (str_starts_with($raw, "\x1f\x8b")) {
            $raw = gzdecode($raw);
            if ($raw === false) {
                throw new \RuntimeException('Archive gzip invalide');
            }
        }

        return self::extractTar($raw);
    }

    /** @return array<string,string> */
    public static function extractZip(string $path): array
    {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            throw new \RuntimeException('Archive zip invalide');
        }
        $files = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (str_ends_with($name, '/')) continue;
            $files[basename($name)] = $zip->getFromIndex($i);
        }
        $zip->close();
        return $files;
    }

    /** Lecture minimale du format tar (ustar / GNU). */
    private static function extractTar(string $raw): array
    {
        $files = [];
        $offset = 0;
        $len = strlen($raw);
        $longName = null;
        while ($offset + 512 <= $len) {
            $header = substr($raw, $offset, 512);
            if (trim($header, "\0") === '') break;

            $name = rtrim(substr($header, 0, 100), "\0");
            $size = octdec(trim(substr($header, 124, 12), "\0 "));
            $type = $header[156];
            $prefix = rtrim(substr($header, 345, 155), "\0");
            if ($prefix !== '' && substr($header, 257, 5) === 'ustar') {
                $name = $prefix . '/' . $name;
            }
            $offset += 512;
            $data = substr($raw, $offset, $size);
            $offset += (int)(ceil($size / 512) * 512);

            if ($type === 'L') { // nom long GNU
                $longName = rtrim($data, "\0");
                continue;
            }
            if ($longName !== null) {
                $name = $longName;
                $longName = null;
            }
            if ($type === '0' || $type === "\0") {
                $files[basename($name)] = $data;
            }
        }
        if (!$files) {
            throw new \RuntimeException('Archive non reconnue (tar.bz2, tar.gz ou zip attendu)');
        }
        return $files;
    }
}
