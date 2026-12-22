<?php

namespace App\Mail;

use App\Models\MeetRegistration;
use App\Models\MeetRoom;
use App\Models\Product;
use App\Services\Media\MediaStorage;
use App\Services\Meet\MeetRooms;
use App\Support\JoinBrand;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The link to a product someone asked for by typing its code in a meeting's
 * chat (App\Services\Selling\Products), in the host's brand. Sent at once
 * (not queued), after the response.
 */
class ProductLinkMail extends Mailable
{
    public function __construct(public MeetRoom $room, public Product $product, public MeetRegistration $registration) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your link: '.$this->product->name);
    }

    public function content(): Content
    {
        $owner = MeetRooms::owner($this->room);
        $image = MediaStorage::assetUrl($this->product->image_path);

        return new Content(
            markdown: 'emails.product-link',
            with: [
                'brand' => JoinBrand::for($owner),
                'hostName' => (string) ($owner?->brandSettings()['name'] ?: $owner?->name),
                'firstName' => explode(' ', trim($this->registration->name))[0] ?: 'there',
                'title' => $this->room->title,
                'name' => (string) $this->product->name,
                'price' => $this->product->price,
                'oldPrice' => $this->product->old_price,
                'off' => $this->product->show_percent !== false ? $this->product->percentOff() : null,
                'button' => $this->product->buttonText(),
                'description' => $this->product->description,
                'image' => $image && str_starts_with($image, 'http') ? $image : null,
                'url' => $this->product->goUrl(['s' => 'email', 'r' => $this->room->code, 'e' => $this->registration->token]),
            ],
        );
    }
}
