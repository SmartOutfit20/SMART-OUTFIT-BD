<?php

namespace App\Http\Controllers;

use App\Models\NewsletterSubscriber;
use Illuminate\Http\Request;

class NewsletterController extends Controller
{
    public function store(Request $request)
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:180'],
        ]);

        $email = mb_strtolower(trim($data['email']));

        $subscriber = NewsletterSubscriber::firstOrCreate(
            ['email' => $email],
            [
                'source' => 'footer',
                'ip_address' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
            ],
        );

        return back()->with(
            'success',
            $subscriber->wasRecentlyCreated
                ? 'Newsletter subscription confirmed.'
                : 'This email is already subscribed.',
        );
    }
}
