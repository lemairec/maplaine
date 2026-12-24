<?php

namespace App\Controller\Agrigps;

use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

use App\Controller\CommonController;
use App\Entity\Agrigps\Balise;
use App\Entity\Agrigps\GpsParcelle;
use App\Entity\Agrigps\LigneGuidage;
use App\Entity\Parcelle;
use App\Service\Carte\EdigeoParser;
use App\Service\Carte\KmlReader;
use App\Service\Carte\ShapefileReader;

use DateTime;

/**
 * Page « Carte » : dossiers (GpsParcelle), balises (gps_balise) et lignes de guidage,
 * avec imports Shapefile / KML / EDIGEO et exports ISOXML / CSV.
 * Portage de ~/workspace/arpentage.
 *
 * Les dossiers sont des GpsParcelle versionnées (une nouvelle ligne à chaque sauvegarde,
 * l'ancienne passe à active=false), au format lu par /api/autosteer :
 * data = {name, contour: [{lat, lon}], flag, surface (ha)}.
 * Les balises et lignes sont rattachées à un dossier par son nom (colonne folder).
 */
class CarteController extends CommonController
{
    private const CSRF_ID = 'carte';

    // ── Pages ────────────────────────────────────────────────────────────────

    #[Route(path: '/carte/editeur', name: 'carte_editeur')]
    public function carteAction(Request $request)
    {
        $this->check_user($request);
        $em = $this->getDoctrine()->getManager();
        $campagne = $this->getCurrentCampagne($request);

        // Parcelles Ma Plaine de la campagne (surcouche en lecture seule)
        $mpParcelles = [];
        foreach ($em->getRepository(Parcelle::class)->getAllForCampagne($campagne) as $p) {
            if (!$p->active || !$p->geoJson) continue;
            $geo = json_decode($p->geoJson, true);
            if (!is_array($geo) || !isset($geo['type'])) continue;
            $mpParcelles[] = [
                'id' => $p->id,
                'name' => $p->completeName,
                'surface' => $p->surface,
                'culture' => $p->culture ? $p->culture->name : '',
                'color' => ($p->culture && $p->culture->color) ? $p->culture->color : '#3388ff',
                'geometry' => $geo,
                'url' => $this->generateUrl('parcelle', ['parcelle_id' => $p->id]),
            ];
        }

        return $this->render('Carte/carte.html.twig', [
            'csrf_id' => self::CSRF_ID,
            'mp_parcelles' => $mpParcelles,
            'campagne' => $campagne,
            'campagnes' => $this->campagnes,
            'campagne_id' => $campagne->id,
        ]);
    }

    #[Route(path: '/carte/import', name: 'carte_import')]
    public function importAction(Request $request)
    {
        $this->check_user($request);
        return $this->render('Carte/import.html.twig', [
            'csrf_id' => self::CSRF_ID,
            'parcelles' => $this->activeParcelles(),
        ]);
    }

    // ── Lecture ──────────────────────────────────────────────────────────────

    #[Route(path: '/carte/api/data', name: 'carte_api_data', methods: ['GET'])]
    public function dataAction(Request $request)
    {
        $this->check_user($request);
        $em = $this->getDoctrine()->getManager();

        $parcelles = $this->activeParcelles();
        $folderIds = [];
        foreach ($parcelles as $p) {
            $folderIds[$p->name] = $p->id;
        }

        $balises = [];
        foreach ($em->getRepository(Balise::class)->getAllByCompany($this->company) as $b) {
            $balises[] = $this->baliseJson($b, $folderIds);
        }
        $lignes = [];
        foreach ($em->getRepository(LigneGuidage::class)->getAllByCompany($this->company) as $l) {
            $lignes[] = $this->ligneJson($l, $folderIds);
        }

        return new JsonResponse([
            'parcelles' => array_map(fn($p) => $this->parcelleJson($p), $parcelles),
            'balises' => $balises,
            'lignes' => $lignes,
        ]);
    }

    // ── Véhicules (caster RTK) ───────────────────────────────────────────────
    // Proxy vers l'API v1 du caster : la clé de l'exploitation reste côté serveur.

    #[Route(path: '/carte/api/vehicules', name: 'carte_api_vehicules', methods: ['GET'])]
    public function vehiculesAction(Request $request)
    {
        $this->check_user($request);
        return $this->rtkGet('/api/v1/vehicles');
    }

    #[Route(path: '/carte/api/vehicules/{vehicule}/trajet', name: 'carte_api_vehicule_trajet', methods: ['GET'])]
    public function vehiculeTrajetAction($vehicule, Request $request)
    {
        $this->check_user($request);
        $date = (string) $request->query->get('date', '');
        if ($date !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return new JsonResponse(['msg' => 'Date invalide (AAAA-MM-JJ)'], 400);
        }
        return $this->rtkGet('/api/v1/vehicles/' . rawurlencode($vehicule) . '/tracks', $date !== '' ? ['date' => $date] : []);
    }

    private function rtkGet(string $path, array $query = []): JsonResponse
    {
        $key = $this->company->rtkApiKey ?? '';
        if (trim($key) === '') {
            return new JsonResponse(['msg' => 'Clé API RTK non configurée pour cette exploitation', 'no_key' => true], 404);
        }
        $base = rtrim($_ENV['RTK_API_URL'] ?? getenv('RTK_API_URL') ?: 'http://rtk.maplaine.fr', '/');
        $url = $base . $path . ($query ? '?' . http_build_query($query) : '');
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . trim($key), 'Accept: application/json'],
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($body === false) {
            return new JsonResponse(['msg' => 'Caster RTK injoignable (' . $base . ') : ' . $error], 502);
        }
        $data = json_decode($body, true);
        if (!is_array($data)) {
            return new JsonResponse(['msg' => 'Réponse invalide du caster RTK (HTTP ' . $status . ')'], 502);
        }
        if ($status === 401) {
            return new JsonResponse(['msg' => 'Clé API RTK refusée'], 502);
        }
        if ($status >= 400) {
            return new JsonResponse(['msg' => $data['error'] ?? ('Erreur caster RTK ' . $status)], $status === 404 ? 404 : 502);
        }
        return new JsonResponse($data);
    }

    // ── Dossiers / parcelles ─────────────────────────────────────────────────

    #[Route(path: '/carte/api/parcelles', name: 'carte_api_parcelle_new', methods: ['POST'])]
    public function parcelleCreateAction(Request $request)
    {
        if ($r = $this->guard($request)) return $r;
        $data = $this->json_body($request);
        $nom = trim($data['nom'] ?? '');
        if ($nom === '') {
            return new JsonResponse(['msg' => 'Nom requis'], 400);
        }
        if ($this->findParcelleByName($nom)) {
            return new JsonResponse(['msg' => 'Un dossier porte déjà ce nom'], 409);
        }
        $p = $this->saveParcelleVersion($nom, $data['geometry'] ?? null, null);
        $this->setParentFolder($p, $data['folder'] ?? null);
        $this->getDoctrine()->getManager()->flush();
        return new JsonResponse($this->parcelleJson($p), 201);
    }

    #[Route(path: '/carte/api/parcelles/{id}', name: 'carte_api_parcelle_edit', methods: ['PUT'])]
    public function parcelleUpdateAction($id, Request $request)
    {
        if ($r = $this->guard($request)) return $r;
        $em = $this->getDoctrine()->getManager();
        $old = $this->findParcelle($id);
        if (!$old) {
            return new JsonResponse(['msg' => 'Dossier introuvable'], 404);
        }
        $data = $this->json_body($request);
        $nom = trim($data['nom'] ?? '') ?: $old->name;

        if ($nom !== $old->name) {
            if ($this->findParcelleByName($nom)) {
                return new JsonResponse(['msg' => 'Un dossier porte déjà ce nom'], 409);
            }
            $this->renameFolder($old->name, $nom);
        }
        $p = $this->saveParcelleVersion($nom, $data['geometry'] ?? null, $old);
        if (array_key_exists('folder', $data)) {
            $this->setParentFolder($p, $data['folder']);
        }
        $em->flush();
        return new JsonResponse($this->parcelleJson($p));
    }

    #[Route(path: '/carte/api/parcelles/{id}', name: 'carte_api_parcelle_delete', methods: ['DELETE'])]
    public function parcelleDeleteAction($id, Request $request)
    {
        if ($r = $this->guard($request)) return $r;
        $em = $this->getDoctrine()->getManager();
        $p = $this->findParcelle($id);
        if (!$p) {
            return new JsonResponse(['msg' => 'Dossier introuvable'], 404);
        }
        // Les parcelles rangées dans ce dossier partent avec lui
        foreach ($this->parcellesInFolder($p->name) as $child) {
            $this->removeParcelleAndChildren($child->name);
        }
        $this->removeParcelleAndChildren($p->name);
        $em->flush();
        return new JsonResponse(['msg' => 'Dossier supprimé']);
    }

    /** Supprime un groupe (dossier sans contour propre) : toutes les parcelles qui y sont rangées. */
    #[Route(path: '/carte/api/groupes', name: 'carte_api_groupe_delete', methods: ['DELETE'])]
    public function groupeDeleteAction(Request $request)
    {
        if ($r = $this->guard($request)) return $r;
        $nom = self::normalizeFolder((string)($this->json_body($request)['nom'] ?? ''));
        $children = $nom === '' ? [] : $this->parcellesInFolder($nom);
        if (!$children) {
            return new JsonResponse(['msg' => 'Groupe introuvable'], 404);
        }
        foreach ($children as $child) {
            $this->removeParcelleAndChildren($child->name);
        }
        $this->getDoctrine()->getManager()->flush();
        return new JsonResponse(['msg' => count($children) . ' parcelle(s) supprimée(s)']);
    }

    // ── Balises ──────────────────────────────────────────────────────────────

    #[Route(path: '/carte/api/balises', name: 'carte_api_balise_new', methods: ['POST'])]
    public function baliseCreateAction(Request $request)
    {
        if ($r = $this->guard($request)) return $r;
        $em = $this->getDoctrine()->getManager();
        $data = $this->json_body($request);
        $nom = trim($data['nom'] ?? '');
        if ($nom === '' || !is_numeric($data['lat'] ?? null) || !is_numeric($data['lng'] ?? null)) {
            return new JsonResponse(['msg' => 'Nom, lat et lng requis'], 400);
        }
        $folder = $this->folderName($data['parcelle_id'] ?? null);
        $b = $this->newBalise($nom, (float)$data['lat'], (float)$data['lng'], $folder);
        if (!$b) {
            return new JsonResponse(['msg' => 'Une balise existe déjà à cet endroit'], 409);
        }
        $em->flush();
        return new JsonResponse($this->baliseJson($b, $folder ? [$folder => $data['parcelle_id']] : []), 201);
    }

    #[Route(path: '/carte/api/balises/{id}', name: 'carte_api_balise_delete', methods: ['DELETE'])]
    public function baliseDeleteAction($id, Request $request)
    {
        if ($r = $this->guard($request)) return $r;
        $em = $this->getDoctrine()->getManager();
        $b = $em->getRepository(Balise::class)->findOneBy(['id' => $id, 'company' => $this->company]);
        if (!$b) {
            return new JsonResponse(['msg' => 'Balise introuvable'], 404);
        }
        $em->remove($b);
        $em->flush();
        return new JsonResponse(['msg' => 'Balise supprimée']);
    }

    // ── Lignes de guidage ────────────────────────────────────────────────────

    #[Route(path: '/carte/api/lignes', name: 'carte_api_ligne_new', methods: ['POST'])]
    public function ligneCreateAction(Request $request)
    {
        if ($r = $this->guard($request)) return $r;
        $em = $this->getDoctrine()->getManager();
        $data = $this->json_body($request);
        $nom = trim($data['nom'] ?? '');
        $points = $this->cleanPoints($data['points'] ?? null);
        if ($nom === '' || count($points) < 2) {
            return new JsonResponse(['msg' => 'Nom et au moins 2 points requis'], 400);
        }
        $l = new LigneGuidage();
        $l->company = $this->company;
        $l->name = $nom;
        $l->points = $points;
        $l->folder = $this->folderName($data['parcelle_id'] ?? null);
        $l->datetime = new DateTime();
        $em->persist($l);
        $em->flush();
        return new JsonResponse($this->ligneJson($l, $l->folder ? [$l->folder => $data['parcelle_id']] : []), 201);
    }

    #[Route(path: '/carte/api/lignes/{id}', name: 'carte_api_ligne_edit', methods: ['PUT'])]
    public function ligneUpdateAction($id, Request $request)
    {
        if ($r = $this->guard($request)) return $r;
        $em = $this->getDoctrine()->getManager();
        $l = $em->getRepository(LigneGuidage::class)->findOneBy(['id' => $id, 'company' => $this->company]);
        if (!$l) {
            return new JsonResponse(['msg' => 'Ligne introuvable'], 404);
        }
        $data = $this->json_body($request);
        $points = $this->cleanPoints($data['points'] ?? null);
        if (count($points) < 2) {
            return new JsonResponse(['msg' => 'Au moins 2 points requis'], 400);
        }
        $nom = trim($data['nom'] ?? '');
        if ($nom !== '') {
            $l->name = $nom;
        }
        if (array_key_exists('parcelle_id', $data)) {
            $l->folder = $this->folderName($data['parcelle_id']);
        }
        $l->points = $points;
        $l->datetime = new DateTime();
        $em->flush();
        return new JsonResponse($this->ligneJson($l, $l->folder ? [$l->folder => $data['parcelle_id'] ?? null] : []));
    }

    #[Route(path: '/carte/api/lignes/{id}', name: 'carte_api_ligne_delete', methods: ['DELETE'])]
    public function ligneDeleteAction($id, Request $request)
    {
        if ($r = $this->guard($request)) return $r;
        $em = $this->getDoctrine()->getManager();
        $l = $em->getRepository(LigneGuidage::class)->findOneBy(['id' => $id, 'company' => $this->company]);
        if (!$l) {
            return new JsonResponse(['msg' => 'Ligne introuvable'], 404);
        }
        $em->remove($l);
        $em->flush();
        return new JsonResponse(['msg' => 'Ligne supprimée']);
    }

    // ── Import ───────────────────────────────────────────────────────────────

    #[Route(path: '/carte/api/import/{format}/preview', name: 'carte_api_import_preview', methods: ['POST'], requirements: ['format' => 'shapefile|kml|cadastre'])]
    public function importPreviewAction($format, Request $request)
    {
        if ($r = $this->guard($request)) return $r;
        $files = $request->files;
        try {
            if ($format === 'shapefile') {
                $shp = $files->get('shp');
                $dbf = $files->get('dbf');
                if (!$shp || !$dbf) {
                    return new JsonResponse(['msg' => '.shp et .dbf requis'], 400);
                }
                $result = (new ShapefileReader())->read($shp->getPathname(), $dbf->getPathname());
            } elseif ($format === 'kml') {
                $kml = $files->get('kml');
                if (!$kml) {
                    return new JsonResponse(['msg' => '.kml, .kmz ou .zip requis'], 400);
                }
                $result = (new KmlReader())->read($kml->getPathname(), $kml->getClientOriginalName());
            } else {
                $cad = $files->get('cadastre');
                if (!$cad) {
                    return new JsonResponse(['msg' => 'Fichier EDIGEO (.tar.bz2 ou .zip) requis'], 400);
                }
                $result = (new EdigeoParser())->parseArchive($cad->getPathname());
                if (!$result['features']) {
                    return new JsonResponse(['msg' => "Aucune parcelle cadastrale trouvée dans l'archive"], 400);
                }
            }
        } catch (\Throwable $e) {
            return new JsonResponse(['msg' => 'Fichier invalide : ' . $e->getMessage()], 400);
        }
        return new JsonResponse($result);
    }

    /**
     * items : [{type: Point|LineString|Polygon, coordinates (lon/lat), nom}]
     * Point -> balise, LineString -> ligne de guidage, Polygon -> dossier avec contour.
     */
    #[Route(path: '/carte/api/import/save', name: 'carte_api_import_save', methods: ['POST'])]
    public function importSaveAction(Request $request)
    {
        if ($r = $this->guard($request)) return $r;
        $em = $this->getDoctrine()->getManager();
        $data = $this->json_body($request);

        $items = is_array($data['items'] ?? null) ? $data['items'] : [];
        $folder = $this->folderName($data['parcelle_id'] ?? null);
        $newFolder = trim($data['new_parcelle_nom'] ?? '');
        // Dossier où ranger les polygones importés (nouveau ou existant)
        $polygonFolder = $newFolder !== '' ? self::normalizeFolder($newFolder) : $folder;
        // Un chemin « Cadastre/ZR » est un groupe : jamais un vrai dossier à créer
        if (str_contains($polygonFolder ?? '', '/')) {
            $newFolder = '';
        }
        // Les balises et lignes ont besoin d'un vrai dossier ; un import de polygones seuls
        // n'en crée pas (simple groupe, pas de parcelle sans contour envoyée à l'autoguidage).
        $hasChildren = (bool)array_filter($items, fn($i) => in_array($i['type'] ?? null, ['Point', 'LineString'], true));
        if (!$hasChildren) {
            $newFolder = '';
        }
        if ($newFolder !== '') {
            $folder = $newFolder;
            if (!$this->findParcelleByName($newFolder)) {
                $this->saveParcelleVersion($newFolder, null, null);
            }
        }

        $counts = ['parcelles' => 0, 'balises' => 0, 'lignes' => 0, 'doublons' => 0, 'ignores' => 0];
        $usedNames = [];
        foreach ($this->activeParcelles() as $p) {
            $usedNames[$p->name] = true;
        }
        if ($polygonFolder) {
            $usedNames[$polygonFolder] = true;
        }

        foreach ($items as $item) {
            $nom = trim((string)($item['nom'] ?? '')) ?: 'Sans nom';
            $coords = $item['coordinates'] ?? null;
            switch ($item['type'] ?? null) {
                case 'Point':
                    if ($this->newBalise($nom, (float)$coords[1], (float)$coords[0], $folder)) {
                        $counts['balises']++;
                    } else {
                        $counts['doublons']++;
                    }
                    break;
                case 'LineString':
                    $l = new LigneGuidage();
                    $l->company = $this->company;
                    $l->name = $nom;
                    $l->points = array_map(fn($c) => [(float)$c[1], (float)$c[0]], $coords);
                    $l->folder = $folder;
                    $l->datetime = new DateTime();
                    $em->persist($l);
                    $counts['lignes']++;
                    break;
                case 'Polygon':
                    // Les noms de dossiers sont uniques : on suffixe en cas de doublon.
                    $name = $nom;
                    for ($k = 2; isset($usedNames[$name]); $k++) {
                        $name = "$nom ($k)";
                    }
                    $usedNames[$name] = true;
                    $np = $this->saveParcelleVersion($name, array_map(fn($c) => [(float)$c[1], (float)$c[0]], $coords[0]), null);
                    $this->setParentFolder($np, $polygonFolder);
                    $counts['parcelles']++;
                    break;
                default:
                    $counts['ignores']++;
            }
        }
        $em->flush();

        $parts = [];
        if ($counts['parcelles']) $parts[] = "{$counts['parcelles']} parcelle(s)";
        if ($counts['balises']) $parts[] = "{$counts['balises']} balise(s)";
        if ($counts['lignes']) $parts[] = "{$counts['lignes']} ligne(s)";
        $msg = ($parts ? implode(' et ', $parts) : 'Rien') . ' importé(s)';
        if ($counts['doublons']) $msg .= " ({$counts['doublons']} balise(s) déjà existante(s) ignorée(s))";
        if ($counts['ignores']) $msg .= " ({$counts['ignores']} géométrie(s) ignorée(s))";
        return new JsonResponse(['msg' => $msg], 201);
    }

    // ── Exports ──────────────────────────────────────────────────────────────

    #[Route(path: '/carte/parcelles/{id}/isoxml', name: 'carte_parcelle_isoxml')]
    public function exportIsoxmlAction($id, Request $request)
    {
        $this->check_user($request);
        $p = $this->findParcelle($id);
        if (!$p) {
            return new JsonResponse(['msg' => 'Parcelle introuvable'], 404);
        }
        $geometry = $this->contourLatLng($p);
        if (!$geometry) {
            return new JsonResponse(['msg' => "Cette parcelle n'a pas de contour"], 400);
        }

        $xe = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES | ENT_XML1, 'UTF-8');
        $areaM2 = (int)round($this->planarAreaM2($geometry));
        $fieldUuid = $this->uuid4();
        $fileBase = preg_replace('/[^A-Za-z0-9_-]+/', '_', trim($p->name)) ?: 'parcelle';
        $needsClose = $geometry[0] != $geometry[count($geometry) - 1];

        // TASKDATA/TASKDATA.XML — géométrie du champ (ISO 11783-10)
        $lines = [
            '<?xml version="1.0" encoding="UTF-8"?>',
            '<ISO11783_TaskData xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" '
            . 'xsi:noNamespaceSchemaLocation="ISO11783_TaskFile_V4-3.xsd" '
            . 'VersionMajor="4" VersionMinor="3" '
            . 'ManagementSoftwareManufacturer="MaPlaine" ManagementSoftwareVersion="1" '
            . 'DataTransferOrigin="1">',
            '  <PFD A="PFD1" C="' . $xe($p->name) . '" D="' . $areaM2 . '">',
            '    <PLN A="1" E="PLN1">',
            '      <LSG A="1">',
        ];
        $ring = $needsClose ? array_merge($geometry, [$geometry[0]]) : $geometry;
        foreach ($ring as $pt) {
            $lines[] = sprintf('        <PNT A="2" C="%.9f" D="%.9f"/>', $pt[0], $pt[1]);
        }
        $lines = array_merge($lines, ['      </LSG>', '    </PLN>', '  </PFD>', '</ISO11783_TaskData>']);
        $taskdata = implode("\n", $lines);

        // TASKDATA/LINKLIST.XML — associe les identifiants internes à l'UUID du champ
        $linklist = implode("\n", [
            '<?xml version="1.0" encoding="UTF-8"?>',
            '<ISO11783LinkList VersionMajor="4" VersionMinor="3" '
            . 'ManagementSoftwareManufacturer="MaPlaine" ManagementSoftwareVersion="1" '
            . 'DataTransferOrigin="1">',
            '  <LGP A="LGP1" B="1">',
            '    <LNK A="PFD1" B="{' . $fieldUuid . '}"/>',
            '    <LNK A="PLN1" B="{' . $this->uuid4() . '}"/>',
            '  </LGP>',
            '</ISO11783LinkList>',
        ]);

        // TASKDATA/AGCOPROP.JSN — métadonnées AGCO
        $agcoprop = json_encode([
            'ggps' => null, 'pdts' => null, 'plns' => null, 'wkrs' => null,
            'VersionMajor' => 1, 'VersionMinor' => 2, 'worked_areas' => null,
        ]);

        // <nom>.kml — copie lisible du contour
        $kmlCoords = implode(' ', array_map(fn($pt) => sprintf('%.9f,%.9f', $pt[1], $pt[0]), $ring));
        $kml = implode("\n", [
            '<?xml version="1.0" encoding="UTF-8"?>',
            '<kml xmlns="http://www.opengis.net/kml/2.2">',
            '<Document>',
            '  <name>' . $xe($p->name) . '</name>',
            '  <Placemark>',
            '    <name>' . $xe($p->name) . '</name>',
            '    <LineString>',
            '      <coordinates>' . $kmlCoords . '</coordinates>',
            '    </LineString>',
            '  </Placemark>',
            '</Document>',
            '</kml>',
        ]);

        // <nom>.ini — manifeste (même UUID que PFD1 dans LINKLIST.XML)
        $ini = implode("\n", [
            '[General]',
            'ExportFormat=Hybrid',
            'Md5=@ByteArray(' . md5($kml) . ')',
            'NAME=' . $p->name,
            'TYPE=1',
            'UUID={' . $fieldUuid . '}',
            'Version=2.1',
        ]);

        $tmp = tempnam(sys_get_temp_dir(), 'isoxml');
        $zip = new \ZipArchive();
        $zip->open($tmp, \ZipArchive::OVERWRITE);
        $zip->addFromString("$fileBase.kml", $kml);
        $zip->addFromString("$fileBase.ini", $ini);
        $zip->addFromString('TASKDATA/TASKDATA.XML', $taskdata);
        $zip->addFromString('TASKDATA/LINKLIST.XML', $linklist);
        $zip->addFromString('TASKDATA/AGCOPROP.JSN', $agcoprop);
        $zip->close();
        $content = file_get_contents($tmp);
        unlink($tmp);

        return $this->download($content, 'application/zip', "$fileBase.zip");
    }

    #[Route(path: '/carte/parcelles/{id}/points.csv', name: 'carte_parcelle_csv')]
    public function exportParcelleCsvAction($id, Request $request)
    {
        $this->check_user($request);
        $p = $this->findParcelle($id);
        if (!$p) {
            return new JsonResponse(['msg' => 'Parcelle introuvable'], 404);
        }
        $geometry = $this->contourLatLng($p);
        if (!$geometry) {
            return new JsonResponse(['msg' => "Cette parcelle n'a pas de contour"], 400);
        }
        return $this->pointsCsv($p->name, $geometry);
    }

    #[Route(path: '/carte/lignes/{id}/points.csv', name: 'carte_ligne_csv')]
    public function exportLigneCsvAction($id, Request $request)
    {
        $this->check_user($request);
        $em = $this->getDoctrine()->getManager();
        $l = $em->getRepository(LigneGuidage::class)->findOneBy(['id' => $id, 'company' => $this->company]);
        if (!$l) {
            return new JsonResponse(['msg' => 'Ligne introuvable'], 404);
        }
        return $this->pointsCsv($l->name, $l->points);
    }

    // ── Outils ───────────────────────────────────────────────────────────────

    /** Authentification + jeton CSRF (en-tête X-CSRF-Token) pour les appels qui modifient. */
    private function guard(Request $request): ?JsonResponse
    {
        $this->check_user($request);
        if (!$this->isCsrfTokenValid(self::CSRF_ID, $request->headers->get('X-CSRF-Token'))) {
            return new JsonResponse(['msg' => 'Jeton CSRF invalide, rechargez la page'], 403);
        }
        return null;
    }

    private function json_body(Request $request): array
    {
        $data = json_decode($request->getContent(), true);
        return is_array($data) ? $data : [];
    }

    private function activeParcelles(): array
    {
        $em = $this->getDoctrine()->getManager();
        $parcelles = $em->getRepository(GpsParcelle::class)->getAllByCompany($this->company);
        return array_values(array_filter($parcelles, fn($p) => $p->name !== ''));
    }

    private function findParcelle($id): ?GpsParcelle
    {
        $em = $this->getDoctrine()->getManager();
        return $em->getRepository(GpsParcelle::class)
            ->findOneBy(['id' => $id, 'company' => $this->company, 'active' => true]);
    }

    private function findParcelleByName(string $name): ?GpsParcelle
    {
        $em = $this->getDoctrine()->getManager();
        return $em->getRepository(GpsParcelle::class)->getActiveByNameCompany($name, $this->company);
    }

    /** Nom du dossier à partir de l'id (version active) d'une GpsParcelle. */
    private function folderName($parcelleId): ?string
    {
        if (!$parcelleId) return null;
        $p = $this->findParcelle($parcelleId);
        return $p ? $p->name : null;
    }

    /**
     * Crée une nouvelle version active de la parcelle et désactive les précédentes.
     * $geometry : [[lat, lng], ...] ou null (null en modification = contour inchangé).
     */
    private function saveParcelleVersion(string $name, ?array $geometry, ?GpsParcelle $previous): GpsParcelle
    {
        $em = $this->getDoctrine()->getManager();
        $data = $previous ? (array)json_decode(json_encode($previous->data), true) : [];

        if ($geometry !== null) {
            $data['contour'] = array_map(fn($pt) => ['lat' => (float)$pt[0], 'lon' => (float)$pt[1]], $this->cleanPoints($geometry));
        }
        $data['contour'] = $data['contour'] ?? [];
        $data['flag'] = $data['flag'] ?? [];
        $data['name'] = $name;
        $surface = $this->geodesicAreaM2(array_map(fn($c) => [$c['lat'], $c['lon']], $data['contour'])) / 10000;
        $data['surface'] = $surface;

        $toDisable = $em->getRepository(GpsParcelle::class)->getAllByNameCompany($name, $this->company);
        if ($previous) {
            $toDisable = array_merge($toDisable, $em->getRepository(GpsParcelle::class)->getAllByNameCompany($previous->name, $this->company));
        }
        foreach ($toDisable as $v) {
            $v->active = false;
        }

        $p = new GpsParcelle();
        $p->company = $this->company;
        $p->name = $name;
        $p->datetime = new DateTime();
        $p->surface = $surface;
        $p->status = 'ok';
        $p->active = true;
        $p->data = $data;
        $em->persist($p);
        return $p;
    }

    /**
     * Range une parcelle dans un dossier (data.folder) ; null ou vide = au premier niveau.
     * Les dossiers s'imbriquent avec « / » : « Cadastre/ZR (02264) ».
     */
    private function setParentFolder(GpsParcelle $p, $folder): void
    {
        $folder = is_string($folder) ? self::normalizeFolder($folder) : '';
        $data = is_array($p->data) ? $p->data : (array)json_decode(json_encode($p->data), true);
        if ($folder === '' || $folder === $p->name) {
            unset($data['folder']);
        } else {
            $data['folder'] = $folder;
        }
        $p->data = $data;
    }

    /** « Cadastre / ZR » -> « Cadastre/ZR » (segments nettoyés, vides retirés) */
    private static function normalizeFolder(string $folder): string
    {
        return implode('/', array_filter(array_map('trim', explode('/', $folder)), fn($x) => $x !== ''));
    }

    /** Parcelles actives rangées dans le dossier $name ou l'un de ses sous-dossiers. */
    private function parcellesInFolder(string $name): array
    {
        return array_values(array_filter($this->activeParcelles(), function ($p) use ($name) {
            $f = is_array($p->data) ? ($p->data['folder'] ?? null) : null;
            return $f !== null && $p->name !== $name && ($f === $name || str_starts_with($f, $name . '/'));
        }));
    }

    /** Désactive toutes les versions d'une parcelle et supprime ses balises et lignes. */
    private function removeParcelleAndChildren(string $name): void
    {
        $em = $this->getDoctrine()->getManager();
        // On garde l'historique : toutes les versions passent inactives.
        foreach ($em->getRepository(GpsParcelle::class)->getAllByNameCompany($name, $this->company) as $v) {
            $v->active = false;
        }
        foreach ([Balise::class, LigneGuidage::class] as $class) {
            foreach ($em->getRepository($class)->findBy(['company' => $this->company, 'folder' => $name]) as $o) {
                $em->remove($o);
            }
        }
    }

    private function renameFolder(string $old, string $new): void
    {
        $em = $this->getDoctrine()->getManager();
        // Les sous-dossiers suivent : « old/ZR » devient « new/ZR »
        foreach ($this->parcellesInFolder($old) as $child) {
            $this->setParentFolder($child, $new . substr($child->data['folder'], strlen($old)));
        }
        foreach ([Balise::class, LigneGuidage::class] as $class) {
            foreach ($em->getRepository($class)->findBy(['company' => $this->company, 'folder' => $old]) as $o) {
                $o->folder = $new;
            }
        }
    }

    /** Crée une balise (non flushée), ou null si une balise existe déjà à ces coordonnées. */
    private function newBalise(string $nom, float $lat, float $lng, ?string $folder): ?Balise
    {
        $em = $this->getDoctrine()->getManager();
        $lat = round($lat, 8);
        $lng = round($lng, 8);
        $myId = strval($lat) . "_" . strval($lng);
        if ($em->getRepository(Balise::class)->getOneByMyId($myId)) {
            return null;
        }
        foreach ($em->getUnitOfWork()->getScheduledEntityInsertions() as $pending) {
            if ($pending instanceof Balise && $pending->myId === $myId) {
                return null;
            }
        }
        $b = new Balise();
        $b->myId = $myId;
        $b->company = $this->company;
        $b->latitude = $lat;
        $b->longitude = $lng;
        $b->name = $nom;
        $b->folder = $folder;
        $b->my_datetime = new DateTime();
        $em->persist($b);
        return $b;
    }

    /** @return array [[lat, lng], ...] avec des floats, points invalides retirés */
    private function cleanPoints($points): array
    {
        if (!is_array($points)) return [];
        $out = [];
        foreach ($points as $pt) {
            if (is_array($pt) && is_numeric($pt[0] ?? null) && is_numeric($pt[1] ?? null)) {
                $out[] = [(float)$pt[0], (float)$pt[1]];
            }
        }
        return $out;
    }

    private function contourLatLng(GpsParcelle $p): array
    {
        $data = json_decode(json_encode($p->data), true);
        $out = [];
        foreach ($data['contour'] ?? [] as $c) {
            if (isset($c['lat'], $c['lon'])) {
                $out[] = [(float)$c['lat'], (float)$c['lon']];
            }
        }
        return $out;
    }

    private function parcelleJson(GpsParcelle $p): array
    {
        $folder = is_array($p->data) ? ($p->data['folder'] ?? null) : null;
        return ['id' => $p->id, 'nom' => $p->name, 'geometry' => $this->contourLatLng($p) ?: null, 'folder' => $folder ?: null];
    }

    private function baliseJson(Balise $b, array $folderIds): array
    {
        return [
            'id' => $b->id, 'nom' => $b->name, 'lat' => $b->latitude, 'lng' => $b->longitude,
            'color' => $b->color, 'parcelle_id' => $b->folder ? ($folderIds[$b->folder] ?? null) : null,
        ];
    }

    private function ligneJson(LigneGuidage $l, array $folderIds): array
    {
        return [
            'id' => $l->id, 'nom' => $l->name, 'points' => $l->points,
            'parcelle_id' => $l->folder ? ($folderIds[$l->folder] ?? null) : null,
        ];
    }

    /** Aire géodésique (m²) d'un polygone [[lat, lng], ...] — même formule que la page. */
    private function geodesicAreaM2(array $pts): float
    {
        $n = count($pts);
        if ($n < 3) return 0.0;
        $R = 6378137.0;
        $d2r = M_PI / 180;
        $area = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $p1 = $pts[$i];
            $p2 = $pts[($i + 1) % $n];
            $area += (($p2[1] - $p1[1]) * $d2r) * (2 + sin($p1[0] * $d2r) + sin($p2[0] * $d2r));
        }
        return abs($area * $R * $R / 2.0);
    }

    /** Aire approximative (m²) via projection équirectangulaire (comme arpentage pour l'ISOXML). */
    private function planarAreaM2(array $pts): float
    {
        $n = count($pts);
        if ($n < 3) return 0.0;
        $R = 6378137.0;
        $lat0 = deg2rad(array_sum(array_column($pts, 0)) / $n);
        $xy = array_map(fn($p) => [deg2rad($p[1]) * cos($lat0) * $R, deg2rad($p[0]) * $R], $pts);
        $area = 0.0;
        for ($i = 0; $i < $n; $i++) {
            [$x1, $y1] = $xy[$i];
            [$x2, $y2] = $xy[($i + 1) % $n];
            $area += $x1 * $y2 - $x2 * $y1;
        }
        return abs($area) / 2.0;
    }

    private function uuid4(): string
    {
        $d = random_bytes(16);
        $d[6] = chr((ord($d[6]) & 0x0f) | 0x40);
        $d[8] = chr((ord($d[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4));
    }

    private function pointsCsv(string $nom, array $points): Response
    {
        $fp = fopen('php://temp', 'w+');
        fwrite($fp, "\xEF\xBB\xBF");
        fputcsv($fp, ['num', 'lat', 'lng'], ';');
        foreach ($points as $i => $pt) {
            fputcsv($fp, [$i + 1, sprintf('%.8f', $pt[0]), sprintf('%.8f', $pt[1])], ';');
        }
        rewind($fp);
        $content = stream_get_contents($fp);
        fclose($fp);
        $safe = preg_replace('/[^A-Za-z0-9_-]/', '_', $nom);
        return $this->download($content, 'text/csv', "{$safe}_points.csv");
    }

    private function download(string $content, string $mime, string $filename): Response
    {
        $response = new Response($content);
        $response->headers->set('Content-Type', $mime);
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT, $filename,
            preg_replace('/[^\x20-\x7e]/', '_', $filename)
        ));
        return $response;
    }
}
