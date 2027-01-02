<?php

namespace App\Repository\Iot;

use DateTime;

class SonnetteHistRepository extends \Doctrine\ORM\EntityRepository
{
    //delai (s), en plus du filtre, laisse au boitier pour envoyer la fin du passage :
    //1 s pour constater la fin, puis l'envoi
    const END_DELAY_S = 4;

    //nombre de passages qui font sonner, pour ce setter. Un passage filtre compte quand sa
    //duree est connue et suffisante, ou si sa fin n'est pas arrivee a temps (signal
    //toujours coupe, ou envoi perdu) : dans le doute on sonne
    function countForSetter($setter){
        $limit = new DateTime();
        $limit->modify('-'.((int) ceil($setter->getActiveFilterMs() / 1000) + self::END_DELAY_S).' seconds');
        return (int) $this->createQueryBuilder('p')
            ->select('COUNT(p.id)')
            ->where('p.setter = :setter')
            ->andWhere('p.filter_ms = 0 OR p.duration >= p.filter_ms OR (p.duration IS NULL AND p.datetime <= :limit)')
            ->setParameter('setter', $setter)
            ->setParameter('limit', $limit)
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
