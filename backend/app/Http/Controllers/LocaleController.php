<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Shared\ActorContext;
use App\Domain\Users\UserService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class LocaleController extends Controller
{
    /** Changes the language of the signed-in user only. */
    public function __invoke(Request $request, UserService $users): RedirectResponse
    {
        $data = $request->validate([
            'locale' => ['required', 'string', Rule::in(array_keys(config('app.locales')))],
        ]);

        $user = $request->user();
        if ($user !== null) {
            $users->setLocale(ActorContext::panel($user), $user, $data['locale']);
        }

        return back(fallback: '/admin');
    }
}
