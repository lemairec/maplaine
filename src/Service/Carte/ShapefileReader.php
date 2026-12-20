<?php

namespace App\Service\Carte;

/**
 * Lecteur minimal de Shapefile (.shp + .dbf) -> features GeoJSON-like (lon/lat).
 * Gère Point, PolyLine, Polygon (et leurs variantes Z/M) ; les autres types sont ignorés.
 */
class ShapefileReader
{
    /** @return array{fields: string[], features: array} */
    public function read(string $shpPath, string $dbfPath): array
    {
        $shapes = $this->readShp(file_get_contents($shpPath));
        [$fields, $records] = $this->readDbf(file_get_contents($dbfPath));

        $features = [];
        foreach ($shapes as $i => $geom) {
            if ($geom === null) continue;
            $features[] = ['geometry' => $geom, 'attributes' => $records[$i] ?? []];
        }
        return ['fields' => $fields, 'features' => $features];
    }

    private function readShp(string $raw): array
    {
        if (strlen($raw) < 100 || unpack('N', $raw, 0)[1] !== 9994) {
            throw new \RuntimeException('Fichier .shp invalide');
        }
        $shapes = [];
        $offset = 100;
        $len = strlen($raw);
        while ($offset + 8 <= $len) {
            $contentLen = unpack('N', $raw, $offset + 4)[1] * 2;
            $content = substr($raw, $offset + 8, $contentLen);
            $offset += 8 + $contentLen;
            $shapes[] = $this->readShape($content);
        }
        return $shapes;
    }

    private function readShape(string $c): ?array
    {
        if (strlen($c) < 4) return null;
        $type = unpack('V', $c, 0)[1];
        switch ($type) {
            case 1: case 11: case 21: // Point, PointZ, PointM
                $p = unpack('ex/ey', $c, 4);
                return ['type' => 'Point', 'coordinates' => [$p['x'], $p['y']]];

            case 3: case 13: case 23:   // PolyLine
            case 5: case 15: case 25:   // Polygon
                $h = unpack('VnumParts/VnumPoints', $c, 36);
                $nParts = $h['numParts'];
                $nPoints = $h['numPoints'];
                $parts = array_values(unpack("V$nParts", $c, 44));
                $base = 44 + 4 * $nParts;
                $pts = [];
                for ($i = 0; $i < $nPoints; $i++) {
                    $p = unpack('ex/ey', $c, $base + 16 * $i);
                    $pts[] = [$p['x'], $p['y']];
                }
                $lines = [];
                for ($k = 0; $k < $nParts; $k++) {
                    $end = $k + 1 < $nParts ? $parts[$k + 1] : $nPoints;
                    $lines[] = array_slice($pts, $parts[$k], $end - $parts[$k]);
                }
                if (in_array($type, [5, 15, 25], true)) {
                    return ['type' => 'Polygon', 'coordinates' => $lines];
                }
                if (count($lines) === 1) {
                    return ['type' => 'LineString', 'coordinates' => $lines[0]];
                }
                return ['type' => 'MultiLineString', 'coordinates' => $lines];

            default:
                return null;
        }
    }

    private function readDbf(string $raw): array
    {
        if (strlen($raw) < 32) {
            throw new \RuntimeException('Fichier .dbf invalide');
        }
        $h = unpack('Cversion/x3/VnumRecords/vheaderLen/vrecordLen', $raw, 0);
        $fields = [];
        for ($pos = 32; $pos + 32 <= $h['headerLen'] && $raw[$pos] !== "\x0D"; $pos += 32) {
            $fields[] = [
                'name' => rtrim(substr($raw, $pos, 11), "\0 "),
                'type' => $raw[$pos + 11],
                'len' => ord($raw[$pos + 16]),
            ];
        }

        $records = [];
        $offset = $h['headerLen'];
        for ($r = 0; $r < $h['numRecords']; $r++) {
            $rec = substr($raw, $offset, $h['recordLen']);
            $offset += $h['recordLen'];
            if ($rec === '' || $rec[0] === "\x1A") break;
            $pos = 1; // octet de suppression
            $attrs = [];
            foreach ($fields as $f) {
                $v = trim(substr($rec, $pos, $f['len']));
                $pos += $f['len'];
                if (!mb_check_encoding($v, 'UTF-8')) {
                    $v = mb_convert_encoding($v, 'UTF-8', 'ISO-8859-1');
                }
                if (in_array($f['type'], ['N', 'F'], true) && is_numeric($v)) {
                    $v = $v + 0;
                }
                $attrs[$f['name']] = $v;
            }
            $records[] = $attrs;
        }

        return [array_column($fields, 'name'), $records];
    }
}
