<?php

namespace App\Modules\Leads\Mail;

use App\Modules\Leads\Models\Lead;
use App\Modules\Listings\Models\Dealer;
use App\Modules\Listings\Models\Listing;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The notification of a dealer about a new request (ADR 0069). With the default MAIL_MAILER=log it is written to the
 * log, not sent: the dealers of the MVP are synthetic and have no inbox. It holds the contact details, so it goes to
 * the dealer and nowhere else; the subject names the request, so a dealer can recognise the rare duplicate.
 */
class LeadNotification extends Mailable
{
    public function __construct(public readonly Lead $lead, public readonly Listing $listing, public readonly Dealer $dealer) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Request #{$this->lead->id} about {$this->listing->title}");
    }

    public function content(): Content
    {
        return new Content(text: 'mail.lead-notification');
    }
}
