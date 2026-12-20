<?php

namespace App\Service\Carte;

/**
 * Parseur EDIGEO (PCI Vecteur / cadastre français) -> features GeoJSON-like (lon/lat).
 * Portage de arpentage/app/edigeo.py.
 */
class EdigeoParser
{
    // Constantes IGN pour la projection Lambert 93 (RGF93 / EPSG:2154)
    private const LAMB93_N = 0.7256077650;
    private const LAMB93_C = 11754255.426;
    private const LAMB93_XS = 700000.0;
    private const LAMB93_YS = 12655612.050;
    private const GRS80_E = 0.08181919104281579;

    // Libellés connus des attributs standards PCI Vecteur
    private const ATTR_LABELS = [
        'SUPF_id' => 'Surface (m²)',
        'TEX_id' => 'Numéro',
        'IDU_id' => 'Identifiant cadastral',
        'COAR_id' => 'Code arpentage',
        'INDP_id' => 'Indice',
    ];

    /** Convertit Lambert 93 (x=est, y=nord) en [lat, lon] WGS84. */
    public static function lambert93ToWgs84(float $x, float $y): array
    {
        $e = self::GRS80_E;
        $R = sqrt(($x - self::LAMB93_XS) ** 2 + ($y - self::LAMB93_YS) ** 2);
        $gamma = atan(($x - self::LAMB93_XS) / (self::LAMB93_YS - $y));
        $lon = deg2rad(3.0) + $gamma / self::LAMB93_N;
        $L = -(1.0 / self::LAMB93_N) * log(abs($R / self::LAMB93_C));
        $phi = 2 * atan(exp($L)) - M_PI / 2;
        for ($i = 0; $i < 6; $i++) {
            $phi = 2 * atan(
                exp($L) * ((1 + $e * sin($phi)) / (1 - $e * sin($phi))) ** ($e / 2)
            ) - M_PI / 2;
        }
        return [rad2deg($phi), rad2deg($lon)];
    }

    /**
     * Parse une archive EDIGEO (.tar.bz2, .tar.gz, .tar ou .zip).
     * @return array{fields: string[], features: array}
     */
    public function parseArchive(string $path): array
    {
        $files = ArchiveReader::extract($path);
        $vecFiles = array_filter(array_keys($files), fn($n) => str_ends_with(strtoupper($n), '.VEC'));
        if (!$vecFiles) {
            throw new \RuntimeException("Aucun fichier .VEC trouvé dans l'archive");
        }

        $arcs = [];             // rid -> [[x, y], ...]
        $features = [];         // rid -> ['class' => ..., 'attrs' => [...]]
        $arcLeftFace = [];      // arc_rid -> face_rid
        $arcRightFace = [];     // arc_rid -> face_rid
        $featurePrimitive = []; // feature_rid -> [prim_type, prim_rid]

        foreach ($vecFiles as $name) {
            $text = mb_convert_encoding($files[$name], 'UTF-8', 'ISO-8859-1');
            foreach ($this->parseRecords($text) as $rec) {
                $rty = $rec['rty'];
                $rid = $rec['rid'];
                $fields = $rec['fields'];
                if ($rty === 'PAR') {
                    $coords = [];
                    foreach ($fields as [$tag, $value]) {
                        if ($tag === 'COR') {
                            $parts = explode(';', trim($value, ';'));
                            $coords[] = [(float)$parts[0], (float)$parts[1]];
                        }
                    }
                    $arcs[$rid] = $coords;
                } elseif ($rty === 'FEA') {
                    $cls = null;
                    $attrs = [];
                    $pending = null;
                    foreach ($fields as [$tag, $value]) {
                        if ($tag === 'SCP' && $cls === null) {
                            $cls = self::lastSegment($value);
                        } elseif ($tag === 'ATP') {
                            $pending = self::lastSegment($value);
                        } elseif ($tag === 'ATV' && $pending) {
                            $attrs[$pending] = $value;
                            $pending = null;
                        }
                    }
                    $features[$rid] = ['class' => $cls, 'attrs' => $attrs];
                } elseif ($rty === 'LNK') {
                    $relCls = null;
                    $partsByType = [];
                    foreach ($fields as [$tag, $value]) {
                        if ($tag === 'SCP' && $relCls === null) {
                            $relCls = self::lastSegment($value);
                        } elseif ($tag === 'FTP') {
                            $segs = explode(';', $value);
                            $n = count($segs);
                            if ($n >= 2) {
                                $partsByType[$segs[$n - 2]][] = $segs[$n - 1];
                            }
                        }
                    }
                    if ($relCls === 'ID_S_RCO_FAC_GCHE' && isset($partsByType['PAR'], $partsByType['PFE'])) {
                        $arcLeftFace[$partsByType['PAR'][0]] = $partsByType['PFE'][0];
                    } elseif ($relCls === 'ID_S_RCO_FAC_DRTE' && isset($partsByType['PAR'], $partsByType['PFE'])) {
                        $arcRightFace[$partsByType['PAR'][0]] = $partsByType['PFE'][0];
                    } elseif ($relCls && str_starts_with($relCls, 'ID_S_RCO_') && isset($partsByType['FEA'])) {
                        $featureRid = $partsByType['FEA'][0];
                        foreach (['PFE', 'PNO', 'PAR'] as $primType) {
                            if (isset($partsByType[$primType])) {
                                $featurePrimitive[$featureRid] = [$primType, $partsByType[$primType][0]];
                                break;
                            }
                        }
                    }
                }
            }
        }

        // face_rid -> arcs orientés qui la bordent
        $faceArcs = [];
        foreach ($arcs as $arcRid => $coords) {
            if (!$coords) continue;
            if (isset($arcLeftFace[$arcRid])) {
                $faceArcs[$arcLeftFace[$arcRid]][] = $coords;
            }
            if (isset($arcRightFace[$arcRid])) {
                $faceArcs[$arcRightFace[$arcRid]][] = array_reverse($coords);
            }
        }

        $result = [];
        foreach ($features as $rid => $feat) {
            if ($feat['class'] !== 'PARCELLE_id') continue;
            $prim = $featurePrimitive[$rid] ?? null;
            if (!$prim || $prim[0] !== 'PFE') continue;

            $rings = $this->buildRings($faceArcs[$prim[1]] ?? []);
            $rings = array_values(array_filter($rings, fn($r) => count($r) >= 4));
            if (!$rings) continue;
            usort($rings, fn($a, $b) => self::ringArea($b) <=> self::ringArea($a));

            $lonLatRings = [];
            foreach ($rings as $ring) {
                $lonLatRings[] = array_map(function ($p) {
                    [$lat, $lon] = self::lambert93ToWgs84($p[0], $p[1]);
                    return [$lon, $lat];
                }, $ring);
            }

            $attrs = $feat['attrs'];
            $idu = $attrs['IDU_id'] ?? '';
            $section = strlen($idu) >= 12 ? substr($idu, 6, 2) : '';
            $numero = $attrs['TEX_id'] ?? '';
            if ($numero === '' && strlen($idu) >= 12) {
                $numero = ltrim(substr($idu, 8), '0') ?: substr($idu, 8);
            }
            $label = trim("$section $numero") ?: ($idu ?: $rid);

            $outAttrs = ['label' => $label, 'section' => $section, 'numero' => $numero];
            foreach ($attrs as $code => $value) {
                $outAttrs[self::ATTR_LABELS[$code] ?? $code] = $value;
            }

            $result[] = [
                'geometry' => ['type' => 'Polygon', 'coordinates' => $lonLatRings],
                'attributes' => $outAttrs,
            ];
        }

        return ['fields' => ['label', 'Surface (m²)', 'Identifiant cadastral'], 'features' => $result];
    }

    /** Découpe un fichier .VEC (lignes CRLF) en records {rty, rid, fields}. */
    private function parseRecords(string $text): array
    {
        $records = [];
        $cur = null;
        foreach (explode("\r\n", $text) as $line) {
            if ($line === '') continue;
            $colon = strpos($line, ':');
            if ($colon === false || $colon < 3) continue;
            $tag = substr($line, 0, 3);
            $value = substr($line, $colon + 1);
            if ($tag === 'RTY') {
                if ($cur !== null) $records[] = $cur;
                $cur = ['rty' => $value, 'rid' => null, 'fields' => []];
            } elseif ($tag === 'RID') {
                if ($cur !== null) $cur['rid'] = $value;
            } elseif (in_array($tag, ['BOM', 'CSE', 'EOM'], true)) {
                continue;
            } elseif ($cur !== null) {
                $cur['fields'][] = [$tag, $value];
            }
        }
        if ($cur !== null) $records[] = $cur;
        return $records;
    }

    /** Raccorde les arcs d'une face en anneaux fermés. */
    private function buildRings(array $bounding): array
    {
        $rings = [];
        $remaining = $bounding;
        while ($remaining) {
            $ring = array_shift($remaining);
            $changed = true;
            while ($changed && !self::same($ring[0], $ring[count($ring) - 1])) {
                $changed = false;
                $last = $ring[count($ring) - 1];
                foreach ($remaining as $i => $seg) {
                    if (self::close($seg[0], $last)) {
                        array_push($ring, ...array_slice($seg, 1));
                    } elseif (self::close($seg[count($seg) - 1], $last)) {
                        array_push($ring, ...array_slice(array_reverse($seg), 1));
                    } else {
                        continue;
                    }
                    unset($remaining[$i]);
                    $remaining = array_values($remaining);
                    $changed = true;
                    break;
                }
            }
            $rings[] = $ring;
        }
        return $rings;
    }

    private static function same(array $a, array $b): bool
    {
        return $a[0] == $b[0] && $a[1] == $b[1];
    }

    private static function close(array $a, array $b, float $tol = 0.05): bool
    {
        return abs($a[0] - $b[0]) < $tol && abs($a[1] - $b[1]) < $tol;
    }

    private static function lastSegment(string $value): string
    {
        $parts = explode(';', $value);
        return end($parts);
    }

    private static function ringArea(array $ring): float
    {
        $area = 0.0;
        $n = count($ring);
        for ($i = 0; $i < $n; $i++) {
            [$x1, $y1] = $ring[$i];
            [$x2, $y2] = $ring[($i + 1) % $n];
            $area += $x1 * $y2 - $x2 * $y1;
        }
        return abs($area);
    }
}
