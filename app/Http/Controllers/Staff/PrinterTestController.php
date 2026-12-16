<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Uji printer": the outlet tries its Bluetooth receipt printers from a staff phone (Web Bluetooth in Chrome), before
 * kitchen and bar tickets replace the screens. Nothing is stored; the page prints a sample ticket only.
 */
class PrinterTestController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $device = $request->attributes->get('device');

        return Inertia::render('staf/UjiPrinter', [
            'outlet' => $device->outlet->name,
            'staff' => $request->attributes->get('staff')->name,
        ]);
    }
}
