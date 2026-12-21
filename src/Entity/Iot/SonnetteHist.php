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
}
