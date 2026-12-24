<?php

namespace App\Http\Controllers;

use App\Services\Photos\SmallPhotos;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The first request for a small copy of a product's photo: draws it where the web server looks for it, so the next
 * request does not come here (SmallPhotos says how and why).
 */
class SmallPhotoController extends Controller
{
    public function __invoke(string $address, SmallPhotos $photos): Response
    {
        [$width, $stamp, $path] = [...explode('/', $address, 3), '', ''];
        try {
            $file = $photos->file($width, $stamp, $path);
        } catch (Throwable $exception) {
            // The address is right, so the original is there: the visitor sees the picture, only heavier. Not kept by the
            // browser: the next visit may find the copy drawn.
            Log::warning('A small copy of a product photo was not made.', ['photo' => $path, 'width' => $width, 'reason' => $exception->getMessage()]);

            return new RedirectResponse('/storage/'.SmallPhotos::encoded($path), 302, ['Cache-Control' => 'no-store']);
        }
        if ($file === null) {
            return new Response('Not found', 404, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        return new BinaryFileResponse($file, 200, ['Cache-Control' => 'public, max-age=31536000, immutable']);
    }
}
