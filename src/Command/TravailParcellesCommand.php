<?php

namespace App\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use App\Controller\Materiel\MaterielPositionController;
use App\Entity\Materiel\MaterielPosition;
use App\Entity\Materiel\MaterielTravail;

/**
 * Recalcule début / fin / temps indicatif de chaque parcelle des travaux
 * à partir de l'historique des positions GPS.
 */
class TravailParcellesCommand extends Command
{
    private const MAX_GAP_SECONDS = 600;

    protected function configure()
    {
        $this
            ->setName('travail_parcelles')
            ->setDescription('Recalcule début, fin et temps passé par parcelle des travaux matériel');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $em = $this->getApplication()->getKernel()->getContainer()->get('doctrine')->getManager();

        $travauxIds = array_map(fn($t) => $t->id, $em->getRepository(MaterielTravail::class)->findAll());
        $io->progressStart(count($travauxIds));

        foreach ($travauxIds as $travailId) {
            $travail = $em->getRepository(MaterielTravail::class)->find($travailId);

            $geos = [];
            foreach ($travail->parcelles as $tp) {
                $tp->datetimeBegin = null;
                $tp->datetimeEnd = null;
                $tp->duree = 0;
                $geos[$tp->id] = $tp->parcelle->geoJson ? json_decode($tp->parcelle->geoJson, true) : null;
            }

            $begin = (clone $travail->date)->setTime(0, 0, 0);
            $end = (clone $travail->date)->setTime(23, 59, 59);
            $positions = $em->getRepository(MaterielPosition::class)->createQueryBuilder('p')
                ->where('p.materiel = :materiel')
                ->andWhere('p.company = :company')
                ->andWhere('p.datetime BETWEEN :begin AND :end')
                ->setParameter('materiel', $travail->materiel)
                ->setParameter('company', $travail->company)
                ->setParameter('begin', $begin)
                ->setParameter('end', $end)
                ->orderBy('p.datetime', 'ASC')
                ->getQuery()->getResult();

            $previous = null;   // datetime de la position précédente
            $previousIn = [];   // tp ids contenant la position précédente
            foreach ($positions as $pos) {
                $in = [];
                foreach ($travail->parcelles as $tp) {
                    $geo = $geos[$tp->id];
                    if (!$geo || !isset($geo['coordinates'])) {
                        continue;
                    }
                    if (!MaterielPositionController::isPointInGeoJsonPolygon($pos->latitude, $pos->longitude, $geo)) {
                        continue;
                    }
                    $in[$tp->id] = true;
                    if (!$tp->datetimeBegin) {
                        $tp->datetimeBegin = $pos->datetime;
                    }
                    if ($previous && isset($previousIn[$tp->id])) {
                        $gap = $pos->datetime->getTimestamp() - $previous->getTimestamp();
                        if ($gap > 0 && $gap <= self::MAX_GAP_SECONDS) {
                            $tp->duree += $gap;
                        }
                    }
                    $tp->datetimeEnd = $pos->datetime;
                }
                $previous = $pos->datetime;
                $previousIn = $in;
            }

            $em->flush();
            $em->clear();
            $io->progressAdvance();
        }

        $io->progressFinish();
        $io->success('Travaux recalculés : ' . count($travauxIds));
        return 0;
    }
}
