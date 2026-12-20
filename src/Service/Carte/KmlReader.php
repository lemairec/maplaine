<?php

namespace App\Service\Carte;

/**
 * Lit un .kml, .kmz ou un export Fendt (.zip contenant un .kml)
 * -> features GeoJSON-like (lon/lat).
 */
class KmlReader
{
    /** @return array{fields: string[], features: array} */
    public function read(string $path, string $originalName): array
    {
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (in_array($ext, ['kmz', 'zip'], true)) {
            $raw = null;
            foreach (ArchiveReader::extractZip($path) as $name => $content) {
                if (str_ends_with(strtolower($name), '.kml')) {
                    $raw = $content;
                    break;
                }
            }
            if ($raw === null) {
                throw new \RuntimeException('Archive invalide ou aucun fichier .kml trouvé');
            }
        } else {
            $raw = file_get_contents($path);
        }

        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($raw, LIBXML_NONET);
        libxml_use_internal_errors($prev);
        if (!$ok) {
            throw new \RuntimeException('KML invalide');
        }

        $features = [];
        foreach ($doc->getElementsByTagNameNS('*', 'Placemark') as $pm) {
            $name = '';
            foreach ($pm->childNodes as $child) {
                if ($child instanceof \DOMElement && $child->localName === 'name') {
                    $name = trim($child->textContent);
                    break;
                }
            }

            $geom = null;
            if ($c = $this->coords($pm, 'Point')) {
                $geom = ['type' => 'Point', 'coordinates' => $c[0]];
            } elseif ($c = $this->coords($pm, 'LineString')) {
                $geom = ['type' => 'LineString', 'coordinates' => $c];
            } elseif ($c = $this->coords($pm, 'outerBoundaryIs')) {
                $geom = ['type' => 'Polygon', 'coordinates' => [$c]];
            }
            if ($geom) {
                $features[] = ['geometry' => $geom, 'attributes' => ['name' => $name]];
            }
        }

        return ['fields' => ['name'], 'features' => $features];
    }

    /** Coordonnées [[lon, lat], ...] du premier <parent>/<coordinates> trouvé dans le placemark. */
    private function coords(\DOMElement $pm, string $parent): ?array
    {
        $parents = $pm->getElementsByTagNameNS('*', $parent);
        if (!$parents->length) return null;
        $coordsEl = $parents->item(0)->getElementsByTagNameNS('*', 'coordinates');
        if (!$coordsEl->length) return null;

        $out = [];
        foreach (preg_split('/\s+/', trim($coordsEl->item(0)->textContent)) as $token) {
            $parts = explode(',', $token);
            if (count($parts) >= 2 && is_numeric($parts[0]) && is_numeric($parts[1])) {
                $out[] = [(float)$parts[0], (float)$parts[1]];
            }
        }
        return $out ?: null;
    }
}
