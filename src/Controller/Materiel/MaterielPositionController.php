<?php

namespace App\Controller\Materiel;

use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\JsonResponse;
use DateTime;

use App\Controller\CommonController;
use App\Entity\Company;
use App\Entity\Campagne;
use App\Entity\Parcelle;
use App\Entity\User;
use App\Entity\Materiel\Materiel;
use App\Entity\Materiel\MaterielPosition;
use App\Entity\Materiel\MaterielTravail;
use App\Entity\Materiel\MaterielTravailParcelle;

class MaterielPositionController extends CommonController
{
    // Au-delà de cet écart entre 2 positions, on ne compte pas le temps (perte de signal, pause...)
    private const MAX_GAP_SECONDS = 600;

    /**
     * POST /api/materiel/position
     *
     * Body JSON:
     *   user      : user GUID
     *   tracteur  : materiel GUID
     *   latitude  : float
     *   longitude : float
     *
     * The company is resolved from the parcelle the position falls into,
     * searched across all companies the user belongs to.
     */
    #[Route(path: '/api/materiel/position', name: 'api_materiel_position', methods: ['POST'])]
    public function position(Request $request): JsonResponse
    {
        $em = $this->getDoctrine()->getManager();
        $data = json_decode($request->getContent(), true);

        if (!$data) {
            return new JsonResponse(['error' => 'Invalid JSON'], 400);
        }

        $user = $em->getRepository(User::class)->find($data['user'] ?? '');
        if (!$user) {
            return new JsonResponse(['error' => 'User not found'], 404);
        }

        $materiel = $em->getRepository(Materiel::class)->find($data['tracteur'] ?? '');
        if (!$materiel) {
            return new JsonResponse(['error' => 'Materiel not found'], 404);
        }

        $lat = (float) ($data['latitude'] ?? 0);
        $lon = (float) ($data['longitude'] ?? 0);
        $now = new DateTime();
        $today = new DateTime('today');

        $company = null;
        $companyParcelles = [];
        foreach ($em->getRepository(Company::class)->getAllForUser($user) as $candidateCompany) {
            $campagnes = $em->getRepository(Campagne::class)->getAllforCompany($candidateCompany);
            if (empty($campagnes)) {
                continue;
            }

            foreach( $campagnes as $campagne) {
                if (true) {
                    $parcelles = $em->getRepository(Parcelle::class)->getAllForCampagneWithoutActive($campagne);
                
                    foreach ($parcelles as $parcelle) {
                        if (!$parcelle->geoJson) {
                            continue;
                        }
                        $geo = json_decode($parcelle->geoJson, true);
                        if (!$geo || !isset($geo['coordinates'])) {
                            continue;
                        }
                        if (self::isPointInGeoJsonPolygon($lat, $lon, $geo)) {
                            $company = $candidateCompany;
                            $companyParcelles = $parcelles;
                            break 2;
                        }
                    }
                }
            }
        }

        if (!$company) {
            $company = $materiel->company;
        }

        $position = new MaterielPosition();
        $position->company = $company;
        $position->materiel = $materiel;
        $position->datetime = $now;
        $position->latitude = $lat;
        $position->longitude = $lon;
        $em->persist($position);

        $travail = $em->getRepository(MaterielTravail::class)->findByMaterielCompanyDate($materiel, $company, $today);
        // Heure de la position précédente (avant mise à jour du travail)
        $previous = $travail ? clone $travail->datetimeEnd : null;
        if (!$travail) {
            $travail = new MaterielTravail();
            $travail->company = $company;
            $travail->materiel = $materiel;
            $travail->date = $today;
            $travail->datetimeBegin = $now;
            $travail->datetimeEnd = $now;
            $em->persist($travail);
            $em->flush();
        } else {
            $travail->datetimeEnd = $now;
            $em->persist($travail);
        }

        $linked = [];
        foreach ($travail->parcelles as $tp) {
            $linked[$tp->parcelle->id] = $tp;
        }

        foreach ($companyParcelles as $parcelle) {
            if (!$parcelle->geoJson) {
                continue;
            }
            $geo = json_decode($parcelle->geoJson, true);
            if (!$geo || !isset($geo['coordinates'])) {
                continue;
            }
            if (!self::isPointInGeoJsonPolygon($lat, $lon, $geo)) {
                continue;
            }

            $tp = $linked[$parcelle->id] ?? null;
            if (!$tp) {
                $tp = new MaterielTravailParcelle();
                $tp->travail = $travail;
                $tp->parcelle = $parcelle;
                $tp->datetimeBegin = $now;
                $tp->duree = 0;
                $travail->parcelles[] = $tp;
                $linked[$parcelle->id] = $tp;
            } else {
                if (!$tp->datetimeBegin) {
                    $tp->datetimeBegin = $now;
                }
                // La position précédente était déjà dans cette parcelle : on cumule l'écart
                if ($previous && $tp->datetimeEnd
                    && $tp->datetimeEnd->format('Y-m-d H:i:s') === $previous->format('Y-m-d H:i:s')) {
                    $gap = $now->getTimestamp() - $previous->getTimestamp();
                    if ($gap > 0 && $gap <= self::MAX_GAP_SECONDS) {
                        $tp->duree = (int) $tp->duree + $gap;
                    }
                }
            }
            $tp->datetimeEnd = $now;
            $em->persist($tp);
        }

        $em->flush();

        $parcellesResult = [];
        foreach ($travail->parcelles as $tp) {
            $parcellesResult[] = [
                'id'   => $tp->parcelle->id,
                'name' => $tp->parcelle->completeName,
                'datetime_begin' => $tp->datetimeBegin ? $tp->datetimeBegin->format('Y-m-d H:i:s') : null,
                'datetime_end'   => $tp->datetimeEnd ? $tp->datetimeEnd->format('Y-m-d H:i:s') : null,
                'duree'          => (int) $tp->duree,
            ];
        }

        return new JsonResponse([
            'travail_id'     => $travail->id,
            'date'           => $travail->date->format('Y-m-d'),
            'datetime_begin' => $travail->datetimeBegin->format('Y-m-d H:i:s'),
            'datetime_end'   => $travail->datetimeEnd->format('Y-m-d H:i:s'),
            'parcelles'      => $parcellesResult,
        ]);
    }

    /**
     * Ray-casting point-in-polygon on a GeoJSON Polygon or MultiPolygon.
     * GeoJSON coordinates are [longitude, latitude].
     */
    public static function isPointInGeoJsonPolygon(float $lat, float $lon, array $geo): bool
    {
        if ($geo['type'] === 'Polygon') {
            return self::isPointInRings($lat, $lon, $geo['coordinates']);
        }

        if ($geo['type'] === 'MultiPolygon') {
            foreach ($geo['coordinates'] as $rings) {
                if (self::isPointInRings($lat, $lon, $rings)) {
                    return true;
                }
            }
        }

        return false;
    }

    public static function isPointInRings(float $lat, float $lon, array $rings): bool
    {
        $exterior = $rings[0];
        if (!self::raycast($lat, $lon, $exterior)) {
            return false;
        }
        // exclude holes
        for ($i = 1; $i < count($rings); $i++) {
            if (self::raycast($lat, $lon, $rings[$i])) {
                return false;
            }
        }
        return true;
    }

    public static function raycast(float $lat, float $lon, array $ring): bool
    {
        $n = count($ring);
        $inside = false;
        for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
            $xi = $ring[$i][0]; // longitude
            $yi = $ring[$i][1]; // latitude
            $xj = $ring[$j][0];
            $yj = $ring[$j][1];
            if ((($yi > $lat) !== ($yj > $lat)) &&
                ($lon < ($xj - $xi) * ($lat - $yi) / ($yj - $yi) + $xi)) {
                $inside = !$inside;
            }
        }
        return $inside;
    }
}
