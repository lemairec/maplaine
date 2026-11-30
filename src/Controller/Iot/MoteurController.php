<?php

namespace App\Controller\Iot;

use Symfony\Component\Routing\Annotation\Route;
use App\Controller\CommonController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use DateTime;

use App\Entity\Company;
use App\Entity\Iot\Iot;
use App\Entity\Iot\Temperature;
use App\Entity\Iot\Moteur;
use App\Entity\Iot\MoteurHist;

use App\Form\Iot\MoteurType;

//COMPTE
//ECRITURE
//OPERATION


class MoteurController extends CommonController
{
    public function getMoteur($em, $on_off, $balise_str, $no, $company, $temp){
        $moteur = $em->getRepository(Moteur::class)->getOrCreate($company, $balise_str."_".$no);
        $moteur->my_last_value = $on_off;
        $moteur->last_update = new DateTime();
        $moteur->last_temperature = $temp;
        $em->persist($moteur);
        $em->flush();
        $moteur->calculate();

        $moteur_hist = new MoteurHist();
        $moteur_hist->moteur = $moteur;
        $moteur_hist->temp_ext = $temp;
        $moteur_hist->on_off = $on_off;
        $moteur_hist->desired_on_off = $moteur->desired;
        $moteur_hist->temp_sonde = NULL;
        if($moteur->balise){
            $moteur_hist->temp_sonde = $moteur->balise->last_temp;
        }
        $moteur_hist->datetime = new DateTime();
        $moteur_hist->debug = $moteur->debug;
        if($temp > -100){
            $em->getRepository(MoteurHist::class)->addHist($moteur_hist);
        }
        
        if($moteur->desired){
            return "\$M".$no.";Y";
        } else {
            return "\$M".$no.";N";
        }
        
    }

    #[Route(path: '/iot/api_moteur', name: 'api_moteur')]
    public function apiMoteur(Request $request)
    {
        $em = $this->getDoctrine()->getManager();

        $m1 = $request->query->get("m1");
        $m2 = $request->query->get("m2");
        $m3 = $request->query->get("m3");
        $m4 = $request->query->get("m4");
        $m5 = $request->query->get("m5");
        $m6 = $request->query->get("m6");
        $m7 = $request->query->get("m7");
        $m8 = $request->query->get("m8");
        $balise_str = $request->query->get("balise");
        $company_str = $request->query->get("company");

        $company = $em->getRepository(Company::class)->findOneByName($company_str);
        if($company == null){
            throw new \Exception("not found Company : ".$company_str.",".$balise_str);
        }
        if($balise_str == null){
            throw new \Exception("not found balise_str : ".$company_str.",".$balise_str);
        }

        $temp = $request->query->get("temp");
        
        if($m1 != NULL){
            $str = $this->getMoteur($em,$m1,$balise_str,"1", $company, $temp);
        }
        if($m2 != NULL){
            $str = $str."\n".$this->getMoteur($em,$m2,$balise_str,"2", $company, $temp);
        }
        if($m3 != NULL){
            $str = $str."\n".$this->getMoteur($em,$m3,$balise_str,"3", $company, $temp);
        }
        if($m4 != NULL){
            $str = $str."\n".$this->getMoteur($em,$m4,$balise_str,"4", $company, $temp);
        }
        if($m5 != NULL){
            $str = $str."\n".$this->getMoteur($em,$m5,$balise_str,"5", $company, $temp);
        }
        if($m6 != NULL){
            $str = $str."\n".$this->getMoteur($em,$m6,$balise_str,"6", $company, $temp);
        }
        if($m7 != NULL){
            $str = $str."\n".$this->getMoteur($em,$m7,$balise_str,"7", $company, $temp);
        }
        if($m8 != NULL){
            $str = $str."\n".$this->getMoteur($em,$m8,$balise_str,"8", $company, $temp);
        }


        return new Response($str);
    }

    #[Route(path: '/silo/moteurs', name: 'silo_moteurs')]
    public function siloMoteurs(Request $request)
    {
        $em = $this->getDoctrine()->getManager();

        $this->check_user($request);
        $moteurs = $em->getRepository(Moteur::class)->getAllForCompany($this->company);

        $balises_names = [];
        $balises_others = [];

        $today = date("d.m.Y");

        foreach($moteurs as $moteur){
            $moteur->calculate();
            if($moteur->label){
                $balises_names[] = $moteur;
            } else {
                $balises_others[] = $moteur;
            }

            if($moteur->balise){
                $moteur->balise->calculateBalise();
                $b2 = $em->getRepository(Temperature::class)->getLast4($moteur->balise);
                if($b2){
                    $moteur->balise->diff = $moteur->balise->last_temp - $b2->temp;
                }

            }


        }

        return $this->render('Iot/moteurs.html.twig', array(
            'balises_names' => $balises_names,
            'balises_others' => $balises_others
        ));
    }

    #[Route(path: '/silo/moteur/{id}', name: 'silo_moteur')]
    public function siloMoteur($id, Request $request)
    {
        $em = $this->getDoctrine()->getManager();
        $duree = $request->query->get('duree');

        $this->check_user($request);
        $moteur = $em->getRepository(Moteur::class)->find($id);
        
        if($moteur == NULL){
            $moteur = new Moteur();
            $moteur->company = $this->company;
        } else {
            $moteur->calculate();
            if($moteur->balise){
                $moteur->balise->calculateBalise();
            }
        }


        $form = $this->createForm(MoteurType::class, $moteur);
        $form->handleRequest($request);

        if ($form->isSubmitted()) {
            $em->persist($moteur);
            $em->flush();
            return $this->redirectToRoute('silo_moteurs');
        }

        
        $moteur_hists = $em->getRepository(MoteurHist::class)->getForMoteur($moteur, $duree);
        $chartjs_temp_ext = ['annee'=> 'temp_ext', 'data' => [], 'color' => "red", 'hidden' => false];
        foreach($moteur_hists as $moteur_hist){
            $chartjs_temp_ext['data'][] = ['date' => $moteur_hist->datetime->format("Y-m-d H:i:s"), 'value' => $moteur_hist->temp_ext > -50 ? $moteur_hist->temp_ext : null, 'name' => "" ];
            
        }

        $chartjs_temp_on_off = ['annee'=> 'on_off', 'data' => [], 'color' => "green", 'hidden' => false];
        foreach($moteur_hists as $moteur_hist){
            $chartjs_temp_on_off['data'][] = ['date' => $moteur_hist->datetime->format("Y-m-d H:i:s"), 'value' => $moteur_hist->on_off*10, 'name' => "" ];
            
        }

        $chartjs_balise = ['annee'=> 'balise', 'data' => [], 'color' => "blue", 'hidden' => false];
        
        $temperatures = $em->getRepository(Temperature::class)->getForBalise($moteur->balise, $duree);
        foreach($temperatures as $temperature){
            $temperature->calculate = $moteur->balise->calculFor($temperature->temp);
            $chartjs_balise['data'][] = ['date' => $temperature->datetime->format("Y-m-d H:i:s"), 'value' => $temperature->calculate, 'name' => "" ];
            
        }

        $chartjss = [$chartjs_temp_ext, $chartjs_temp_on_off, $chartjs_balise];
        
        return $this->render('Iot/moteur.html.twig', array(
            'form' => $form->createView(),
            'moteur' => $moteur,
            'temperatures' => $moteur_hists,
            'chartjss' => $chartjss
        ));
    }

    #[Route(path: '/silo/moteur/{id}/delete', name: 'silo_moteur_delete')]
    public function siloMoteurDelete($id, Request $request)
    {
        $this->check_user($request);
        $em = $this->getDoctrine()->getManager();

        $moteur = $em->getRepository(Moteur::class)->find($id);
        if ($moteur && $moteur->company == $this->company) {
            $em->createQuery('DELETE FROM App\Entity\Iot\MoteurHist h WHERE h.moteur = :moteur')
                ->setParameter('moteur', $moteur)
                ->execute();
            $em->remove($moteur);
            $em->flush();
        }

        return $this->redirectToRoute('silo_moteurs');
    }

}


//http://localhost:8000/iot/api_config?company=dizy&name=iot&version=----&config=$C,MIN,10,TEMP,5,*