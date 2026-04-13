<?php

namespace App\Observers;

use App\Models\ServiceLog;

class ServiceLogObserver
{
    /**
     * Handle the ServiceLog "created" event.
     */
    public function created(ServiceLog $serviceLog): void
    {
        // Maybe update reservation status to completed if ended_at is set
        if ($serviceLog->ended_at && $serviceLog->reservation_id) {
            $serviceLog->reservation()->update(['status' => 'completed']);
        }
    }
}
