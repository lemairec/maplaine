<?php

namespace App\Controller;

use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use App\Entity\Intervention;
use App\Entity\Parcelle;
use App\Entity\EphyUsage;

use App\Controller\CommonController;

use Dompdf\Dompdf;
use Dompdf\Options;

/**
 * Bilan IFT (Indice de Fréquence de Traitement) de l'exploitation.
 *
 * IFT d'un traitement = (dose appliquée / dose de référence) x (surface traitée / surface parcelle)
 * Dose de référence = plus petite dose retenue (Ephy) parmi les usages du produit sur la culture.
 * Si aucune dose de référence n'est trouvée, l'IFT du traitement vaut 1 (règle usuelle).
 */
class IftController extends CommonController
{
    #[Route(path: '/bilan_ift', name: 'bilan_ift')]
    public function bilanIftAction(Request $request)
    {
        $campagne = $this->getCurrentCampagne($request);
        $bilan = $this->computeIft($campagne);

        return $this->render('Bilan/bilan_ift.html.twig', array_merge($bilan, [
            'campagne' => $campagne,
            'campagnes' => $this->campagnes,
            'campagne_id' => $campagne->id,
        ]));
    }

    #[Route(path: '/bilan_ift/csv', name: 'bilan_ift_csv')]
    public function bilanIftCsvAction(Request $request)
    {
        $campagne = $this->getCurrentCampagne($request);
        $bilan = $this->computeIft($campagne);

        $f = fopen('php://temp', 'r+');
        fwrite($f, "\xEF\xBB\xBF"); // BOM UTF-8 pour Excel
        $n = function($v){ return number_format($v, 2, ',', ''); };

        fputcsv($f, ["Bilan IFT", $this->company->name ?? "", "Campagne ".$campagne->name], ';');
        fputcsv($f, [], ';');

        foreach (array_merge(array_values($bilan['groupes']), [$bilan['exploitation']]) as $grp) {
            fputcsv($f, [$grp['name']], ';');
            fputcsv($f, ["Culture", "Surface (ha)", "IFT herbicide", "IFT hors herbicide", "IFT total"], ';');
            foreach ($grp['cultures'] as $c) {
                fputcsv($f, [$c['name'], $n($c['surface']), $n($c['ift_h']), $n($c['ift_hh']), $n($c['ift'])], ';');
            }
            $t = $grp['total'];
            fputcsv($f, ["Total", $n($t['surface']), $n($t['ift_h']), $n($t['ift_hh']), $n($t['ift'])], ';');
            fputcsv($f, [], ';');
        }

        fputcsv($f, ["N°", "Parcelle", "Culture", "Surface (ha)", "Surface engagée (ha)", "IFT herbicide", "IFT hors herbicide", "IFT total"], ';');
        foreach ($bilan['parcelles'] as $p) {
            fputcsv($f, [$p['numero'], $p['name'], $p['culture'], $n($p['surface']), $n($p['surface_engagee']), $n($p['ift_h']), $n($p['ift_hh']), $n($p['ift'])], ';');
        }
        fputcsv($f, [], ';');

        fputcsv($f, ["N°", "Parcelle", "Culture", "Date", "Produit", "AMM", "Herbicide", "Dose appliquée", "Unité", "Dose de référence", "Unité réf.", "IFT", "Remarque"], ';');
        foreach ($bilan['parcelles'] as $p) {
            foreach ($p['traitements'] as $tr) {
                fputcsv($f, [
                    $p['numero'], $p['name'], $p['culture'], $tr['date']->format('d/m/Y'), $tr['produit'], $tr['amm'],
                    $tr['herbicide'] ? "oui" : "non",
                    $n($tr['dose']), $tr['unity'],
                    $tr['dose_ref'] !== null ? $n($tr['dose_ref']) : "", $tr['dose_ref_unity'],
                    $n($tr['ift']), $tr['remarque'],
                ], ';');
            }
        }

        rewind($f);
        $csv = stream_get_contents($f);
        fclose($f);

        $filename = "bilan_ift_".preg_replace('/[^A-Za-z0-9_-]/', '_', $campagne->name).".csv";
        $response = new Response($csv);
        $response->headers->set('Content-Type', 'text/csv; charset=utf-8');
        $response->headers->set('Content-Disposition', 'attachment; filename="'.$filename.'"');
        return $response;
    }

    #[Route(path: '/bilan_ift/pdf', name: 'bilan_ift_pdf')]
    public function bilanIftPdfAction(Request $request)
    {
        $campagne = $this->getCurrentCampagne($request);
        $bilan = $this->computeIft($campagne);

        $html = $this->renderView('Bilan/bilan_ift_pdf.html.twig', array_merge($bilan, [
            'campagne' => $campagne,
            'company_name' => $this->company->name ?? '',
        ]));

        $options = new Options();
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isHtml5ParserEnabled', true);
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        $filename = "bilan_ift_".preg_replace('/[^A-Za-z0-9_-]/', '_', $campagne->name).".pdf";
        return new Response($dompdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    private function computeIft($campagne)
    {
        $em = $this->getDoctrine()->getManager();
        $parcelles = $em->getRepository(Parcelle::class)->getAllForCampagneWithoutActive($campagne);
        $usagesCache = [];

        $res_parcelles = [];
        $groupes = [
            'engagee' => $this->newGroup('Parcelles engagées'),
            'non_engagee' => $this->newGroup('Parcelles non engagées'),
        ];
        $exploitation = $this->newGroup('Exploitation');
        $nb_sans_ref = 0;

        foreach ($parcelles as $p) {
            if ($p->id == '0' || !$p->surface) {
                continue;
            }
            $cultureName = $p->getCultureName();
            $cultureUsages = $this->getCultureUsages($p);

            $row = ['numero' => $p->getNumero(), 'name' => $p->completeName, 'culture' => $cultureName, 'color' => $p->getCultureColor(),
                'surface' => $p->surface, 'ift_h' => 0, 'ift_hh' => 0, 'ift' => 0, 'traitements' => []];

            $interventions = $em->getRepository(Intervention::class)->getAllForParcelle($p, 'ASC');
            foreach ($interventions as $it) {
                foreach ($it->produits as $ip) {
                    $produit = $ip->produit;
                    $ephy = $produit->ephyProduit;
                    // un produit sans Ephy compte s'il a une dose de référence saisie dans l'intervention
                    if ($produit->type != 'phytos' || ($ephy == null && !$ip->doseReference)) {
                        continue;
                    }
                    $dose = $ip->getQuantityHa();
                    if ($dose <= 0) {
                        continue;
                    }

                    $ref = null;
                    if ($ephy && !$ip->doseReference) {
                        if (!array_key_exists($ephy->amm, $usagesCache)) {
                            $usagesCache[$ephy->amm] = $em->getRepository(EphyUsage::class)->findByEphyProduit($ephy);
                        }
                        $ref = $this->getDoseReference($usagesCache[$ephy->amm], $cultureUsages);
                    }

                    $remarque = "";
                    $dose_ref = null;
                    $dose_ref_unity = "";
                    if ($ip->doseReference > 0) {
                        $dose_ref = $ip->doseReference;
                        $dose_ref_unity = $produit->unity."/ha";
                        $ift = $dose / $dose_ref;
                        $remarque = "dose de référence saisie";
                    } elseif ($ref == null) {
                        $ift = 1;
                        $remarque = "dose de référence non trouvée (IFT = 1)";
                        $nb_sans_ref++;
                    } else {
                        $dose_ref = $ref->doseRetenu;
                        $dose_ref_unity = (string) $ref->doseRetenuUnity;
                        $factor = $this->unityFactor($produit->unity, $dose_ref_unity);
                        if ($factor === null) {
                            $factor = 1;
                            $remarque = "unités différentes (".$produit->unity." / ".$dose_ref_unity.")";
                        }
                        $ift = $dose * $factor / $dose_ref;
                    }

                    $herbicide = $this->isHerbicide($ephy, $it);
                    if ($herbicide) {
                        $row['ift_h'] += $ift;
                    } else {
                        $row['ift_hh'] += $ift;
                    }
                    $row['ift'] += $ift;

                    $row['traitements'][] = ['date' => $it->datetime, 'produit' => $produit->name, 'amm' => $ephy ? $ephy->amm : '',
                        'herbicide' => $herbicide, 'dose' => $dose, 'unity' => $produit->unity,
                        'dose_ref' => $dose_ref, 'dose_ref_unity' => $dose_ref_unity, 'ift' => $ift, 'remarque' => $remarque];
                }
            }

            // la parcelle est répartie entre surface engagée et non engagée (même IFT/ha)
            $row['surface_engagee'] = min(max((float) $p->surfaceEngagee, 0), $p->surface);
            $row['surface_non_engagee'] = $p->surface - $row['surface_engagee'];
            $this->addToGroup($groupes['engagee'], $row, $row['surface_engagee']);
            $this->addToGroup($groupes['non_engagee'], $row, $row['surface_non_engagee']);
            $this->addToGroup($exploitation, $row, $p->surface);

            $res_parcelles[] = $row;
        }

        // tri par numéro îlot puis parcelle
        usort($res_parcelles, function($a, $b) {
            $na = array_map('intval', explode('-', $a['numero'] ?: '999999-999999'));
            $nb = array_map('intval', explode('-', $b['numero'] ?: '999999-999999'));
            return $na <=> $nb ?: strcmp($a['name'], $b['name']);
        });

        foreach ($groupes as $key => $grp) {
            $groupes[$key] = $this->finalizeGroup($grp);
        }
        $exploitation = $this->finalizeGroup($exploitation);

        return ['parcelles' => $res_parcelles, 'groupes' => $groupes, 'exploitation' => $exploitation, 'nb_sans_ref' => $nb_sans_ref];
    }

    private function newGroup($name)
    {
        return ['name' => $name, 'cultures' => [], 'total' => ['surface' => 0, 'ift_h' => 0, 'ift_hh' => 0, 'ift' => 0]];
    }

    // cumule les IFT pondérés par la surface
    private function addToGroup(&$grp, $row, $surface)
    {
        if ($surface <= 0) {
            return;
        }
        $c = $row['culture'];
        if (!array_key_exists($c, $grp['cultures'])) {
            $grp['cultures'][$c] = ['name' => $c, 'color' => $row['color'], 'surface' => 0, 'ift_h' => 0, 'ift_hh' => 0, 'ift' => 0];
        }
        foreach (['ift_h', 'ift_hh', 'ift'] as $k) {
            $grp['cultures'][$c][$k] += $row[$k] * $surface;
            $grp['total'][$k] += $row[$k] * $surface;
        }
        $grp['cultures'][$c]['surface'] += $surface;
        $grp['total']['surface'] += $surface;
    }

    // moyennes pondérées par la surface
    private function finalizeGroup($grp)
    {
        foreach ($grp['cultures'] as $key => $c) {
            foreach (['ift_h', 'ift_hh', 'ift'] as $k) {
                $grp['cultures'][$key][$k] = $c['surface'] > 0 ? $c[$k] / $c['surface'] : 0;
            }
        }
        foreach (['ift_h', 'ift_hh', 'ift'] as $k) {
            $grp['total'][$k] = $grp['total']['surface'] > 0 ? $grp['total'][$k] / $grp['total']['surface'] : 0;
        }
        ksort($grp['cultures']);
        return $grp;
    }

    private function getCultureUsages($parcelle)
    {
        $res = [];
        if ($parcelle->culture && $parcelle->culture->metaCulture) {
            foreach (explode(",", (string) $parcelle->culture->metaCulture->cultureUsage) as $c) {
                if (trim($c) != "") {
                    $res[] = trim($c);
                }
            }
        }
        return $res;
    }

    // plus petite dose retenue parmi les usages du produit correspondant à la culture
    private function getDoseReference($usages, $cultureUsages)
    {
        $best = null;
        foreach ($usages as $u) {
            if (!$u->doseRetenu || $u->doseRetenu <= 0) {
                continue;
            }
            foreach ($cultureUsages as $c) {
                if (strpos($u->identifiantUsage, $c) !== false) {
                    if ($best == null || $u->doseRetenu < $best->doseRetenu) {
                        $best = $u;
                    }
                    break;
                }
            }
        }
        return $best;
    }

    private function isHerbicide($ephy, $intervention)
    {
        if ($ephy && stripos((string) $ephy->fonctions, 'herbicide') !== false) {
            return true;
        }
        return stripos((string) $intervention->type, 'desherbage') !== false;
    }

    // facteur pour convertir l'unité du produit vers l'unité de la dose de référence, null si incompatible
    private function unityFactor($produitUnity, $refUnity)
    {
        $a = $this->baseUnity($produitUnity);
        $b = $this->baseUnity(explode("/", $refUnity)[0]);
        if ($a == null || $b == null || $a[0] != $b[0]) {
            return null;
        }
        return $a[1] / $b[1];
    }

    private function baseUnity($unity)
    {
        $u = strtolower(trim((string) $unity));
        $map = [
            'l' => ['L', 1], 'litre' => ['L', 1], 'litres' => ['L', 1],
            'ml' => ['L', 0.001], 'cl' => ['L', 0.01],
            'kg' => ['kg', 1], 'g' => ['kg', 0.001], 't' => ['kg', 1000],
        ];
        return $map[$u] ?? null;
    }
}
