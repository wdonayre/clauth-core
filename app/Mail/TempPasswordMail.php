<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Tells the person an admin set a temporary password on their account (never includes the password). */
class TempPasswordMail extends Mailable
{
    public function __construct(public User $user, public User $by) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'A temporary password was set on your '.\App\Services\Brand::current()['account']);
    }

    public function content(): Content
    {
        return new Content(view: 'mail.temp-password');
    }
}
