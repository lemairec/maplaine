<?php

namespace App\Entity\Iot;

use Doctrine\ORM\Mapping as ORM;

// un passage (demande de sonnerie) d'un setter
#[ORM\Table]
#[ORM\Index(name: 'sonnette_datetime_idx', columns: ['datetime'])]
#[ORM\Entity(repositoryClass: 'App\Repository\Iot\SonnetteHistRepository')]
class SonnetteHist
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    public $id;

    #[ORM\ManyToOne(targetEntity: 'App\Entity\Iot\SonnetteSetter')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public $setter;

    #[ORM\Column(type: 'datetime')]
    public $datetime;

    //temps total pendant lequel le signal a ete coupe (ms), recu a la fin du passage
    #[ORM\Column(type: 'integer', nullable: true)]
    public $duration;

    //nombre de coupures du signal pendant le passage
    #[ORM\Column(type: 'integer', nullable: true)]
    public $cuts;

    //filtre en vigueur au moment du passage (ms), 0 = sans filtre ; fige ici pour que
    //changer le reglage ne modifie pas le compteur, ce qui ferait sonner les listeners
    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    public $filter_ms = 0;

    //passage trop court, qui n'a pas fait sonner
    public function isFiltered(){
        return $this->duration !== null && $this->duration < $this->filter_ms;
    }
}
