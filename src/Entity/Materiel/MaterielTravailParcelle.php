<?php

namespace App\Entity\Materiel;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Table(name: 'materiel_travail_parcelle')]
#[ORM\Entity]
class MaterielTravailParcelle
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue]
    public $id;

    #[ORM\ManyToOne(targetEntity: 'App\Entity\Materiel\MaterielTravail', inversedBy: 'parcelles')]
    #[ORM\JoinColumn(nullable: false)]
    public $travail;

    #[ORM\ManyToOne(targetEntity: 'App\Entity\Parcelle')]
    #[ORM\JoinColumn(nullable: false)]
    public $parcelle;

    // Première et dernière position GPS relevées dans la parcelle
    #[ORM\Column(type: 'datetime', nullable: true)]
    public $datetimeBegin;

    #[ORM\Column(type: 'datetime', nullable: true)]
    public $datetimeEnd;

    // Temps indicatif passé dans la parcelle, en secondes
    #[ORM\Column(type: 'integer', nullable: true)]
    public $duree = 0;

    public function getDureeStr(): string
    {
        $min = intdiv((int) $this->duree, 60);
        if ($min < 60) {
            return $min . ' min';
        }
        return intdiv($min, 60) . 'h' . str_pad((string) ($min % 60), 2, '0', STR_PAD_LEFT);
    }
}
