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
        $page = $home->payload();

        return Inertia::render('Home', $page)
            ->withViewData('head', $head->home($request, $page['goods'], $home->largestKinds(StorefrontHead::KINDS), $page['conditions'], array_column($page['brands'], 'name')));
    }
}
