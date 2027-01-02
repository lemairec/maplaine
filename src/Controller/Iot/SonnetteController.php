<?php

namespace App\Controller\Iot;

use Symfony\Component\Routing\Annotation\Route;
use App\Controller\CommonController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use DateTime;

use App\Entity\Company;
use App\Entity\Iot\SonnetteEvent;
use App\Entity\Iot\SonnetteHist;
use App\Entity\Iot\SonnetteListener;
use App\Entity\Iot\SonnetteSetter;

use App\Form\Iot\SonnetteListenerType;
use App\Form\Iot\SonnetteSetterType;

class SonnetteController extends CommonController
{
    private function getCompanyApi($em, Request $request){
        $company_str = $request->query->get("company");
        $sonnette_str = $request->query->get("sonnette");

        $company = $em->getRepository(Company::class)->findOneByName($company_str);
        if($company == null){
            throw new \Exception("not found Company : ".$company_str.",".$sonnette_str);
        }
        if($sonnette_str == null){
            throw new \Exception("not found sonnette_str : ".$company_str.",".$sonnette_str);
        }
        return $company;
    }

    //enregistre la connexion d'un boitier (listener ou setter) : date, wifi (dBm), version
    private function updateDevice($device, Request $request){
        $device->last_update = new DateTime();
        $wifi = $request->query->get("wifi");
        if($wifi !== null && is_numeric($wifi)){
            $device->last_dbm = (int) $wifi;
        }
        $version = $request->query->get("v");
        if($version !== null && $version !== ''){
            $device->version = substr($version, 0, 255);
        }
    }

    //enregistre le demarrage ou la reconnexion signale par le boitier, s'il y en a un ;
    //a appeler avant updateDevice, qui ecrase la date de derniere connexion
    //  &event=boot&reason=poweron&uptime=12   ou   &event=reconnect&offline=85
    private function saveEvent($em, $device, Request $request){
        $type = $request->query->get("event");
        if($type !== "boot" && $type !== "reconnect"){
            return;
        }
        $event = new SonnetteEvent();
        if($device instanceof SonnetteSetter){
            $event->setter = $device;
        } else {
            $event->listener = $device;
        }
        $event->datetime = new DateTime();
        $event->type = $type;
        if($type === "boot"){
            $event->reason = substr((string) $request->query->get("reason"), 0, 20) ?: null;
            if($device->last_update){
                $event->offline = max(0, time() - $device->last_update->getTimestamp());
            }
        } else {
            $event->offline = max(0, (int) $request->query->get("offline"));
        }
        $em->persist($event);
    }

    //$filter_ms : duree mini du passage pour faire sonner les listeners, 0 = tout de suite
    private function ring($em, SonnetteSetter $setter, $filter_ms = 0){
        $now = new DateTime();
        $setter->last_ring = $now;

        $hist = new SonnetteHist();
        $hist->setter = $setter;
        $hist->datetime = $now;
        $hist->filter_ms = $filter_ms;
        $em->persist($hist);
        $em->flush();
        return $hist;
    }

    //objet de la company courante, sinon 404
    private function findOwned($em, $class, $id){
        $item = $em->getRepository($class)->find($id);
        if($item == null || $item->company->id != $this->company->id){
            throw $this->createNotFoundException();
        }
        return $item;
    }

    // listener : interroge le serveur chaque seconde, le serveur renvoie le compteur
    // de passages de son setter ; s'il a augmente le listener sonne.
    // Le listener est identifie par "device" (a defaut "sonnette") ; il est rattache
    // au setter "sonnette" a son premier appel.
    //http://localhost:8000/sonnette/api_listener?company=dizy&sonnette=portail&device=cuisine
    #[Route(path: '/sonnette/api_listener', name: 'sonnette_api_listener')]
    public function apiListener(Request $request)
    {
        $em = $this->getDoctrine()->getManager();
        $company = $this->getCompanyApi($em, $request);
        $sonnette_str = $request->query->get("sonnette");
        $device = $request->query->get("device") ?: $sonnette_str;

        $listener = $em->getRepository(SonnetteListener::class)->getOrCreate($company, $device);
        if($listener->id == null){
            $listener->setter = $em->getRepository(SonnetteSetter::class)->getOrCreate($company, $sonnette_str);
        }
        $this->saveEvent($em, $listener, $request);
        $this->updateDevice($listener, $request);
        $em->flush();

        $count = 0;
        if($listener->setter){
            $count = $em->getRepository(SonnetteHist::class)->countForSetter($listener->setter);
        }
        $listener->last_count = $count;
        $em->flush();

        return new Response("".$count);
    }

    //setter : un passage, incremente le compteur ; ses listeners sonnent a leur prochain appel
    //(avec un filtre : seulement une fois la duree connue, voir api_ring_end)
    //http://localhost:8000/sonnette/api_ring?company=dizy&sonnette=portail
    #[Route(path: '/sonnette/api_ring', name: 'sonnette_api_ring')]
    public function apiRing(Request $request)
    {
        $em = $this->getDoctrine()->getManager();
        $company = $this->getCompanyApi($em, $request);

        $setter = $em->getRepository(SonnetteSetter::class)->getOrCreate($company, $request->query->get("sonnette"));
        $this->updateDevice($setter, $request);
        $hist = $this->ring($em, $setter, $setter->getActiveFilterMs());

        return new Response("\$SON;OK;".$hist->id);
    }

    //setter : fin du passage "id" (renvoye par api_ring), avec le temps pendant lequel
    //le signal a ete coupe (ms) et le nombre de coupures
    //http://localhost:8000/sonnette/api_ring_end?company=dizy&sonnette=portail&id=12&duration=850&cuts=1
    #[Route(path: '/sonnette/api_ring_end', name: 'sonnette_api_ring_end')]
    public function apiRingEnd(Request $request)
    {
        $em = $this->getDoctrine()->getManager();
        $company = $this->getCompanyApi($em, $request);

        $setter = $em->getRepository(SonnetteSetter::class)->getOrCreate($company, $request->query->get("sonnette"));
        $this->updateDevice($setter, $request);

        $hist = $em->getRepository(SonnetteHist::class)->find((int) $request->query->get("id"));
        if($hist && $hist->setter === $setter){
            $hist->duration = max(0, (int) $request->query->get("duration"));
            $hist->cuts = max(0, (int) $request->query->get("cuts"));
        }
        $em->flush();

        return new Response("\$SON;OK");
    }

    //setter : signale sa presence (date, wifi, version) sans sonner ; a appeler
    //au moins toutes les 2 minutes pour rester affiche en ligne
    //http://localhost:8000/sonnette/api_is_alive?company=dizy&sonnette=portail&wifi=-60&v=1.0
    #[Route(path: '/sonnette/api_is_alive', name: 'sonnette_api_is_alive')]
    public function apiIsAlive(Request $request)
    {
        $em = $this->getDoctrine()->getManager();
        $company = $this->getCompanyApi($em, $request);

        $setter = $em->getRepository(SonnetteSetter::class)->getOrCreate($company, $request->query->get("sonnette"));
        $this->saveEvent($em, $setter, $request);
        $this->updateDevice($setter, $request);
        $em->flush();

        return new Response("\$SON;OK");
    }

    #[Route(path: '/silo/sonnettes', name: 'silo_sonnettes')]
    public function siloSonnettes(Request $request)
    {
        $em = $this->getDoctrine()->getManager();
        $this->check_user($request);

        $setters = $em->getRepository(SonnetteSetter::class)->getAllForCompany($this->company);
        $listeners = $em->getRepository(SonnetteListener::class)->getAllForCompany($this->company);

        return $this->render('Iot/sonnettes.html.twig', array(
            'setters' => $setters,
            'listeners' => $listeners,
        ));
    }

    #[Route(path: '/silo/sonnette/{id}/ring', name: 'silo_sonnette_ring')]
    public function siloSonnetteRing($id, Request $request)
    {
        $this->check_user($request);
        $em = $this->getDoctrine()->getManager();

        $setter = $this->findOwned($em, SonnetteSetter::class, $id);
        $this->ring($em, $setter);

        return $this->redirectToRoute('silo_sonnette', ['id' => $id]);
    }

    //page d'un setter ; id "0" pour en creer un
    #[Route(path: '/silo/sonnette/{id}', name: 'silo_sonnette')]
    public function siloSonnette($id, Request $request)
    {
        $em = $this->getDoctrine()->getManager();
        $this->check_user($request);

        if($id == "0"){
            $setter = new SonnetteSetter();
            $setter->company = $this->company;
        } else {
            $setter = $this->findOwned($em, SonnetteSetter::class, $id);
        }

        $form = $this->createForm(SonnetteSetterType::class, $setter);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $em->persist($setter);
            $em->flush();
            return $this->redirectToRoute('silo_sonnettes');
        }

        $listeners = $setter->id ? $em->getRepository(SonnetteListener::class)->getForSetter($setter) : [];
        $duree = $request->query->get('duree');
        $min_ms = $request->query->get('filtre') ? (int) $setter->filter_ms : 0;
        $hists = $setter->id ? $em->getRepository(SonnetteHist::class)->getForSetter($setter, $duree, $min_ms) : [];

        return $this->render('Iot/sonnette.html.twig', array(
            'form' => $form->createView(),
            'setter' => $setter,
            'listeners' => $listeners,
            'sonnette_hists' => $hists,
            'duree' => $duree,
            'min_ms' => $min_ms,
            'events' => $setter->id ? $em->getRepository(SonnetteEvent::class)->getForSetter($setter) : [],
        ));
    }

    #[Route(path: '/silo/sonnette/{id}/delete', name: 'silo_sonnette_delete')]
    public function siloSonnetteDelete($id, Request $request)
    {
        $this->check_user($request);
        $em = $this->getDoctrine()->getManager();

        $em->remove($this->findOwned($em, SonnetteSetter::class, $id));
        $em->flush();

        return $this->redirectToRoute('silo_sonnettes');
    }

    #[Route(path: '/silo/sonnette_listener/{id}', name: 'silo_sonnette_listener')]
    public function siloSonnetteListener($id, Request $request)
    {
        $em = $this->getDoctrine()->getManager();
        $this->check_user($request);

        $listener = $this->findOwned($em, SonnetteListener::class, $id);
        $setters = $em->getRepository(SonnetteSetter::class)->getAllForCompany($this->company);

        $form = $this->createForm(SonnetteListenerType::class, $listener, ['setters' => $setters]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $em->flush();
            return $this->redirectToRoute('silo_sonnettes');
        }

        return $this->render('Iot/sonnette_listener.html.twig', array(
            'form' => $form->createView(),
            'listener' => $listener,
            'events' => $em->getRepository(SonnetteEvent::class)->getForListener($listener),
        ));
    }

    #[Route(path: '/silo/sonnette_listener/{id}/delete', name: 'silo_sonnette_listener_delete')]
    public function siloSonnetteListenerDelete($id, Request $request)
    {
        $this->check_user($request);
        $em = $this->getDoctrine()->getManager();

        $em->remove($this->findOwned($em, SonnetteListener::class, $id));
        $em->flush();

        return $this->redirectToRoute('silo_sonnettes');
    }
}
