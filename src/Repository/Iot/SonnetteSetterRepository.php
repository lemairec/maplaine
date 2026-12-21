<?php

namespace App\Repository\Iot;

use App\Entity\Iot\SonnetteSetter;

class SonnetteSetterRepository extends \Doctrine\ORM\EntityRepository
{
    public function getOrCreate($company, $name){
        $item = $this->findOneBy(['company' => $company, 'name' => $name]);
        if($item == NULL){
            $item = new SonnetteSetter();
            $item->company = $company;
            $item->name = $name;
            $this->getEntityManager()->persist($item);
        }
        return $item;
    }

    public function getAllForCompany($company){
        return $this->findBy(['company' => $company], ['name' => 'ASC']);
    }
}
