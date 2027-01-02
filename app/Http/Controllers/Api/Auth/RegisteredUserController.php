<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Notifications\MailNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Inertia\Inertia;
use Inertia\Response;
use Illuminate\Support\Facades\Notification;

class RegisteredUserController extends Controller
{
    /**
     * Display the registration view.
     */
    public function create(): Response
    {
        return Inertia::render('Auth/Register');
    }

    // users
    public function register(Request $request)
    {
        $validation = $request->validate([
            'email' => 'required|string',
            'password' => 'required|string'
        ]);

        $client = Client::where('email', $validation['email'])->whereNull('deleted_at')->first();

        if ($client) {
            return response()->json([
                'success' => false,
                'message' => 'Пользователь с таким email уже зарегистрирован.',
            ], 401);
        }

        $client = Client::create([
            'email' => $validation['email'],
            'password' => Hash::make($validation['password']),
            'bonus_balance' => 0.0,
            'verification_code' => rand(1000, 9999),
            'verification_sent' => now(),
        ]);

        Notification::route('mail', $client->email)->notify(new MailNotification(
            $client->email,
            $client->verification_code
        ));

        // send email notification password
        return response()->json([
            'success' => true,
            'message' => 'Код подтверждения был отправлен на ваш email.',
        ]);
    }
}
