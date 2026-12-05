<?php

namespace App\Mail;

use App\Models\Order;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * E-mail envoyé après chaque commande.
 *
 * Le même mail sert à trois destinataires :
 *
 * - client  : confirmation de sa commande ;
 * - admin   : alerte de nouvelle commande (toute la commande) ;
 * - vendeur : alerte limitée à ses propres produits.
 *
 * Il est envoyé immédiatement (sans file d'attente),
 * après la validation de la commande.
 */
class OrderPlacedMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param string $audience client | admin | vendeur
     */
    public function __construct(
        public Order $order,
        public User $recipient,
        public string $audience,
        public ?string $trackingUrl = null
    ) {
        // Textes automatiques de Laravel (pied de page...) en français.
        $this->locale('fr');
    }

    public function envelope(): Envelope
    {
        $subject = match ($this->audience) {
            'client' => 'Confirmation de votre commande #' . $this->order->id,
            'vendeur' => 'Nouvelle commande de vos produits #' . $this->order->id,
            default => 'Nouvelle commande #' . $this->order->id,
        };

        return new Envelope(
            subject: $subject,
        );
    }

    public function content(): Content
    {
        $this->order->loadMissing([
            'user:id,name,email',
            'items.product:id,name,user_id',
        ]);

        /*
         * Un vendeur ne voit que les lignes de ses produits.
         */
        $items = $this->audience === 'vendeur'
            ? $this->order->items->filter(
                fn ($item) => (int) $item->product?->user_id === (int) $this->recipient->id
            )
            : $this->order->items;

        $total = $items->sum(
            fn ($item) => $item->price * $item->quantity
        );

        return new Content(
            markdown: 'mail.orders.placed',
            with: [
                'order' => $this->order,
                'recipient' => $this->recipient,
                'audience' => $this->audience,
                'items' => $items->values(),
                'trackingUrl' => $this->trackingUrl,
                'total' => $total,
                'url' => rtrim((string) config('services.frontend.url'), '/') . '/Commandes',
            ],
        );
    }
}
