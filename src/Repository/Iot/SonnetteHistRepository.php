<?php

namespace App\Repository\Iot;

use DateTime;

class SonnetteHistRepository extends \Doctrine\ORM\EntityRepository
{
    //nombre total de passages (demandes de sonnerie) pour ce setter
    function countForSetter($setter){
        return (int) $this->createQueryBuilder('p')
            ->select('COUNT(p.id)')
            ->where('p.setter = :setter')
            ->setParameter('setter', $setter)
            ->getQuery()->getSingleScalarResult();
    }

    //$min_ms : masque les passages dont le signal a ete coupe moins de $min_ms ;
    //ceux sans duree connue (bouton "Sonner", fin non recue) restent affiches
    function getForSetter($setter, $duree, $min_ms = 0){
        $date = new DateTime();
        if($duree == "all"){
            $date->modify('-24 month');
        } else if($duree == "6m"){
            $date->modify('-6 month');
        } else if($duree == "1w"){
            $date->modify('-7 day');
        } else if($duree == "1d"){
            $date->modify('-1 day');
        } else {
            $date->modify('-1 month');
        }
        $qb = $this->createQueryBuilder('p')
            ->where('p.setter = :setter')
            ->andWhere('p.datetime > :my_date')
            ->orderBy('p.datetime', 'DESC')
            ->setParameter('setter', $setter)
            ->setParameter('my_date', $date);
        if($min_ms > 0){
            $qb->andWhere('p.duration IS NULL OR p.duration >= :min_ms')
                ->setParameter('min_ms', $min_ms);
        }
        return $qb->getQuery()->getResult();
    }
}
