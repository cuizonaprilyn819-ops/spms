<?php

namespace App\Http\Controllers;

use App\Services\TargetCarryForward;
use Illuminate\Http\Request;

class CarryForwardController extends Controller
{
    public function __invoke(Request $request, int $balance, TargetCarryForward $carry)
    {
        $draft = $carry->prepare($request->user(), $balance);

        return redirect()->route('target-drafts.review', $draft);
    }
}
