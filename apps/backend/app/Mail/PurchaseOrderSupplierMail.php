<?php

namespace App\Mail;

use App\Models\PurchaseOrder;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class PurchaseOrderSupplierMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public PurchaseOrder $purchaseOrder) {}

    public function envelope(): Envelope
    {
        $num = $this->purchaseOrder->po_number ?? $this->purchaseOrder->id;

        return new Envelope(subject: 'Purchase order '.$num.' — '.config('app.name'));
    }

    public function content(): Content
    {
        return new Content(view: 'emails.purchase-order-supplier');
    }
}
