<?php

namespace App\Http\Controllers;

use App\Services\Catalog\StorefrontHead;
use App\Services\Catalog\StorefrontHome;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class HomeController extends Controller
{
    public function __invoke(StorefrontHome $home, StorefrontHead $head, Request $request): Response
    {
        return Inertia::render('Home', $home->payload())->withViewData('head', $head->home($request));
    }
}
