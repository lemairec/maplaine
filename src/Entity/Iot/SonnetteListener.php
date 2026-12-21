<?php

namespace App\Entity\Iot;

use Doctrine\ORM\Mapping as ORM;

// carillon : interroge le serveur chaque seconde (api_listener) et sonne
// quand le compteur de passages de son setter augmente
#[ORM\Table(name: 'sonnette_listener')]
#[ORM\UniqueConstraint(name: 'sonnette_listener_name_idx', columns: ['company_id', 'name'])]
#[ORM\Entity(repositoryClass: 'App\Repository\Iot\SonnetteListenerRepository')]
class SonnetteListener
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    public $id;

    #[ORM\ManyToOne(targetEntity: 'App\Entity\Company')]
    #[ORM\JoinColumn(nullable: false)]
    public $company;

    //parametre "device" envoye par le boitier (a defaut, le parametre "sonnette")
    #[ORM\Column(type: 'string', length: 255)]
    public $name;

    #[ORM\Column(type: 'string', length: 255)]
    public $label = "";

    //setter ecoute ; rattache au premier appel, modifiable sur la page du listener
    #[ORM\ManyToOne(targetEntity: 'App\Entity\Iot\SonnetteSetter')]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public $setter;

    //derniere connexion
    #[ORM\Column(type: 'datetime', nullable: true)]
    public $last_update;

    //dernier niveau wifi recu (dBm)
    #[ORM\Column(type: 'integer', nullable: true)]
    public $last_dbm;

    //version du firmware
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    public $version;

    //dernier compteur de passages renvoye
    #[ORM\Column(type: 'integer', nullable: true)]
    public $last_count;

    public function isOnline($seconds = 120){
        return $this->last_update && $this->last_update->getTimestamp() > time() - $seconds;
    }

    public function __toString(){
        return $this->label ?: $this->name;
    }
}
