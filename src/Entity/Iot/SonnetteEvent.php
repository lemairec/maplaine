<?php

namespace App\Entity\Iot;

use Doctrine\ORM\Mapping as ORM;

// demarrage ou reconnexion d'un boitier, signale par le firmware (parametre "event").
// Concerne soit un setter, soit un listener.
#[ORM\Table(name: 'sonnette_event')]
#[ORM\Index(name: 'sonnette_event_datetime_idx', columns: ['datetime'])]
#[ORM\Entity(repositoryClass: 'App\Repository\Iot\SonnetteEventRepository')]
class SonnetteEvent
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    public $id;

    #[ORM\ManyToOne(targetEntity: 'App\Entity\Iot\SonnetteSetter')]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    public $setter;

    #[ORM\ManyToOne(targetEntity: 'App\Entity\Iot\SonnetteListener')]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    public $listener;

    //date de reception, donc du retour en ligne
    #[ORM\Column(type: 'datetime')]
    public $datetime;

    //"boot" ou "reconnect"
    #[ORM\Column(type: 'string', length: 20)]
    public $type;

    //cause du demarrage (poweron, brownout, panic, wdt...)
    #[ORM\Column(type: 'string', length: 20, nullable: true)]
    public $reason;

    //duree hors ligne (s) ; pour un "boot", temps ecoule depuis la derniere connexion
    #[ORM\Column(type: 'integer', nullable: true)]
    public $offline;

    public function getLabel(){
        if($this->type == "reconnect"){
            return "Reconnexion";
        }
        switch($this->reason){
            case "poweron": return "Démarrage (mise sous tension)";
            case "brownout": return "Démarrage (baisse de tension)";
            case "panic":
            case "wdt": return "Démarrage (plantage)";
        }
        return "Démarrage".($this->reason ? " (".$this->reason.")" : "");
    }

    public function getOfflineStr(){
        if($this->offline === null){
            return "-";
        }
        $s = $this->offline;
        if($s < 60){
            return $s." s";
        }
        if($s < 3600){
            return intdiv($s, 60)." min";
        }
        if($s < 86400){
            return sprintf("%d h %02d", intdiv($s, 3600), intdiv($s % 3600, 60));
        }
        return intdiv($s, 86400)." j ".intdiv($s % 86400, 3600)." h";
    }
}
