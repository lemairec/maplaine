<?php

namespace App\Entity\Agrigps;

use App\Repository\Agrigps\LigneGuidageRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Table(name: 'gps_ligne_guidage')]
#[ORM\Entity(repositoryClass: LigneGuidageRepository::class)]
class LigneGuidage
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    public $id;

    #[ORM\ManyToOne(targetEntity: 'App\Entity\Company')]
    #[ORM\JoinColumn(nullable: true)]
    public $company;

    #[ORM\Column(type: 'string', length: 255)]
    public $name = "";

    // [[lat, lng], ...]
    #[ORM\Column(type: 'json')]
    public $points = [];

    // Dossier (nom de la GpsParcelle) auquel la ligne est rattachée
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    public $folder = null;

    #[ORM\Column(type: 'datetime')]
    public $datetime;
}
