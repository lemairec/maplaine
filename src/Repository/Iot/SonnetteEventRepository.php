<?php

namespace App\Repository\Iot;

class SonnetteEventRepository extends \Doctrine\ORM\EntityRepository
{
    //derniers evenements du setter
    function getForSetter($setter, $limit = 50){
        return $this->findBy(['setter' => $setter], ['datetime' => 'DESC', 'id' => 'DESC'], $limit);
    }

    //derniers evenements du listener
    function getForListener($listener, $limit = 50){
        return $this->findBy(['listener' => $listener], ['datetime' => 'DESC', 'id' => 'DESC'], $limit);
    }
}
