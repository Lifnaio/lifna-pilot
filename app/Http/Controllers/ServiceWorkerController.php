<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;
use Lifnaio\LifnaUi\ServiceWorker;

class ServiceWorkerController extends Controller
{
    public function __invoke(): Response
    {
        return response(ServiceWorker::script([
            'name' => 'Lifna Pilot',
            'icon' => '/images/pilot-icon-192.png',
            'badge' => '/images/pilot-badge-96.png',
            'home' => route('dashboard', absolute: false),
        ]), 200, ServiceWorker::HEADERS);
    }
}
