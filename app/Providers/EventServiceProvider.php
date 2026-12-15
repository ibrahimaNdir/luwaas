<?php

namespace App\Providers;

use App\Events\BailCree;
use App\Events\BailSigne;
use App\Events\DemandeAcceptee;
use App\Events\DemandeAnnulee;
use App\Events\DemandeLogementRecue;
use App\Events\DemandeRappelJ7;
use App\Events\DemandeRefusee;
use App\Listeners\NotifierBailleurBailSigne;
use App\Listeners\NotifierBailleurDemandeAnnulee;
use App\Listeners\NotifierBailleurNouvelleDemande;
use App\Listeners\NotifierLocataireBailCree;
use App\Listeners\NotifierLocataireDemandeAcceptee;
use App\Listeners\NotifierLocataireDemandeRefusee;
use App\Listeners\NotifierRappelDemandeJ7;
use App\Models\Propriete;
use App\Observers\ProprieteObserver;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Event;

class EventServiceProvider extends ServiceProvider
{
    /**
     * The event to listener mappings for the application.
     *
     * @var array<class-string, array<int, class-string>>
     */
    protected $listen = [
        DemandeLogementRecue::class => [
            NotifierBailleurNouvelleDemande::class,
        ],
        DemandeAcceptee::class => [
            NotifierLocataireDemandeAcceptee::class,
        ],
        DemandeRefusee::class => [
            NotifierLocataireDemandeRefusee::class,
        ],
        DemandeAnnulee::class => [
            NotifierBailleurDemandeAnnulee::class,
        ],
        BailCree::class => [
            NotifierLocataireBailCree::class,
        ],
        BailSigne::class => [
            NotifierBailleurBailSigne::class,
        ],
        DemandeRappelJ7::class => [
            NotifierRappelDemandeJ7::class,
        ],

    ];

    protected $observers = [
        Propriete::class => ProprieteObserver::class,
    ];

    /**
     * Register any events for your application.
     */
    public function boot(): void
    {
        //
    }

    /**
     * Determine if events and listeners should be automatically discovered.
     */
    public function shouldDiscoverEvents(): bool
    {
        return false;
    }
}
