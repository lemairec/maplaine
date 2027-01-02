<?php

namespace App\Entity\Iot;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

// detecteur devant la porte : appelle le serveur a chaque passage (api_ring).
// Un setter peut avoir plusieurs listeners (carillons).
#[ORM\Table(name: 'sonnette_setter')]
#[ORM\UniqueConstraint(name: 'sonnette_setter_name_idx', columns: ['company_id', 'name'])]
#[ORM\Entity(repositoryClass: 'App\Repository\Iot\SonnetteSetterRepository')]
class SonnetteSetter
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    public $id;

    #[ORM\ManyToOne(targetEntity: 'App\Entity\Company')]
    #[ORM\JoinColumn(nullable: false)]
    public $company;

    //parametre "sonnette" envoye par le boitier
    #[ORM\Column(type: 'string', length: 255)]
    public $name;

    #[ORM\Column(type: 'string', length: 255)]
    public $label = "";

    #[ORM\Column(type: 'text', nullable: true)]
    public $description = "";

    //derniere connexion
    #[ORM\Column(type: 'datetime', nullable: true)]
    public $last_update;

    //dernier niveau wifi recu (dBm)
    #[ORM\Column(type: 'integer', nullable: true)]
    public $last_dbm;

    //version du firmware
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    public $version;

    //dernier passage (boitier ou bouton "Sonner")
    #[ORM\Column(type: 'datetime', nullable: true)]
    public $last_ring;

    //filtre des passages courts, applique par le serveur : les listeners ne sonnent que si
    //le signal est coupe au moins filter_ms (voir SonnetteHistRepository::countForSetter)
    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    public $filter_on = false;

    #[ORM\Column(type: 'integer', options: ['default' => 500])]
    #[Assert\NotBlank]
    #[Assert\Range(min: 100, max: 10000)]
    public $filter_ms = 500;

    //duree mini pour sonner (ms), 0 si le filtre est desactive
    public function getActiveFilterMs(){
        return $this->filter_on ? (int) $this->filter_ms : 0;
    }

    public function isOnline($seconds = 120){
        return $this->last_update && $this->last_update->getTimestamp() > time() - $seconds;
    }

    public function __toString(){
        return $this->label ?: $this->name;
    }
}
