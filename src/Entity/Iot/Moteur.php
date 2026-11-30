<?php

namespace App\Entity\Iot;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: 'App\Repository\Iot\MoteurRepository')]
class Moteur
{
    public function __construct()
    {
        $this->id = Uuid::v4();
    }

    #[ORM\Id]
    #[ORM\Column(type: 'guid', unique: true)]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: 'doctrine.uuid_generator')]
    public $id;

    /**
     * @var string
     */
    #[ORM\Column(name: 'name', type: 'string', length: 255)]
    public $name;

    #[ORM\ManyToOne(targetEntity: 'App\Entity\Company')]
    #[ORM\JoinColumn(nullable: false)]
    public $company;


    #[ORM\Column(type: 'string', length: 255)]
    public $label = "";

    #[ORM\Column(type: 'text', nullable: true)]
    public $description = "";

    #[ORM\Column(type: 'datetime', nullable: true)]
    public $last_update;

    #[ORM\Column(type: 'integer', nullable: true)]
    public $my_last_value;

    #[ORM\Column(type: 'integer', nullable: true)]
    public $ecart_temperature_hc;

    #[ORM\Column(type: 'integer', nullable: true)]
    public $ecart_temperature_hp;

    #[ORM\Column(type: 'integer', nullable: true)]
    public $is_auto;

    #[ORM\ManyToOne(targetEntity: 'App\Entity\Iot\Balise')]
    #[ORM\JoinColumn(nullable: true)]
    public $balise;

    #[ORM\Column(type: 'string', length: 20, nullable: true)]
    public $type_temperature = 'balise';

    #[ORM\Column(type: 'float', nullable: true)]
    public $temperature_fixe;

    #[ORM\Column(type: 'float', nullable: true)]
    public $last_temperature;

    const MODE_AUTO = 'auto';
    const MODE_MANUEL = 'manuel';
    const MODE_TIMER = 'timer';

    /** Au-delà de ce délai sans remontée du boitier, le moteur est considéré hors ligne. */
    const OFFLINE_MINUTES = 15;

    /** auto (différence de température), manuel (marche/arrêt forcé), timer (plage horaire) */
    #[ORM\Column(type: 'string', length: 20, nullable: true)]
    public $mode;

    /** mode manuel : 1 = marche forcée, 0 = arrêt forcé */
    #[ORM\Column(type: 'boolean', nullable: true)]
    public $manuel_on = false;

    #[ORM\Column(type: 'time', nullable: true)]
    public $timer_start;

    #[ORM\Column(type: 'time', nullable: true)]
    public $timer_end;

    public $desired;

    public $debug;

    public $is_ok = false;

    /** Mode effectif : les anciens moteurs sans mode retombent sur is_auto. */
    public function getMode(): string
    {
        if ($this->mode) {
            return $this->mode;
        }
        return $this->is_auto ? self::MODE_AUTO : self::MODE_MANUEL;
    }

    public function setMode($mode)
    {
        $this->mode = $mode;
        $this->is_auto = ($mode === self::MODE_AUTO) ? 1 : 0;
    }

    public function getModeLabel(): string
    {
        switch ($this->getMode()) {
            case self::MODE_AUTO: return 'Auto';
            case self::MODE_TIMER: return 'Timer';
            default: return 'Manuel';
        }
    }

    public function isHeureCreuse(): bool
    {
        $heure = (int) date('H');
        return $heure >= 22 || $heure < 6;
    }

    public function getEcartActuel()
    {
        return $this->isHeureCreuse() ? $this->ecart_temperature_hc : $this->ecart_temperature_hp;
    }

    /** Température de référence (sonde ou fixe) */
    public function getTemperatureReference()
    {
        if ($this->type_temperature === 'fixe') {
            return $this->temperature_fixe;
        }
        return $this->balise ? $this->balise->last_temp : null;
    }

    /** Vrai si l'heure courante est dans la plage du timer (gère le passage de minuit). */
    public function isInTimerRange(?\DateTimeInterface $now = null): bool
    {
        if (!$this->timer_start || !$this->timer_end) {
            return false;
        }
        $now = ($now ?? new \DateTime())->format('H:i');
        $start = $this->timer_start->format('H:i');
        $end = $this->timer_end->format('H:i');
        if ($start === $end) {
            return false;
        }
        if ($start < $end) {
            return $now >= $start && $now < $end;
        }
        return $now >= $start || $now < $end;
    }

    /** Le boitier a appelé l'API il y a moins de OFFLINE_MINUTES minutes. */
    public function isOnline(): bool
    {
        if (!$this->last_update) {
            return false;
        }
        $limite = new \DateTime('-'.self::OFFLINE_MINUTES.' minutes');
        return $this->last_update >= $limite;
    }

    /** La sonde extérieure du boitier renvoie une valeur plausible. */
    public function isSondeExtOk(): bool
    {
        return $this->last_temperature !== null && $this->last_temperature > -50;
    }

    public function calculate(){
        $this->debug = 'init';
        $this->desired = 0;

        // état de la remontée du boitier
        $this->is_ok = $this->isOnline();

        switch ($this->getMode()) {
            case self::MODE_MANUEL:
                $this->desired = $this->manuel_on ? 1 : 0;
                $this->debug = $this->manuel_on ? 'manuel on' : 'manuel off';
                return;

            case self::MODE_TIMER:
                if (!$this->timer_start || !$this->timer_end) {
                    $this->debug = 'timer non defini';
                    return;
                }
                $this->desired = $this->isInTimerRange() ? 1 : 0;
                $this->debug = 'timer '.$this->desired;
                return;
        }

        // mode auto : différence de température
        if($this->type_temperature !== 'fixe' && !$this->balise){
            $this->debug = 'balise null';
            return;
        }

        if(!$this->is_ok){
            $this->debug = 'moteur hors ligne';
            return;
        }

        if(!$this->isSondeExtOk()){
            $this->debug = 'sonde ext ko';
            return;
        }

        $balise_temp = $this->getTemperatureReference();
        if($balise_temp === null){
            $this->debug = 'temperature fixe non definie';
            return;
        }

        $temperature_ext = $this->last_temperature;
        $diff = $this->getEcartActuel();

        if($balise_temp > $temperature_ext + $diff){
            $this->debug = 'ok 1';
            $this->desired = 1;
        } else {
            $this->debug = 'ok 0';
            $this->desired = 0;
        }
    }

    public function __toString ( ){
        return $this->name." ".$this->label;
    }
}
