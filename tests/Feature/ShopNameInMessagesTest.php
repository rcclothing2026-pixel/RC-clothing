<?php

namespace Tests\Feature;

use App\Mail\AbandonedCartEmail;
use App\Mail\OrderConfirmation;
use App\Mail\WelcomeEmail;
use App\Models\Order;
use App\Models\SavedCart;
use App\Models\Subscriber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/** This code came from the sister shop: customers must only ever read Racket Club's own name. */
class ShopNameInMessagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_emails_carry_racket_clubs_name(): void
    {
        $order = Order::create(['number' => 'N-1', 'status' => 'paid', 'subtotal' => 1000, 'total' => 1000, 'shipping_address' => ['city' => 'x']]);
        $cart = new SavedCart(['token' => 'abc', 'items' => []]);
        $cart->token = 'abc';
        $subscriber = new Subscriber(['email' => 'a@example.test']);
        $subscriber->unsubscribe_token = 'abc';

        foreach ([new OrderConfirmation($order), new AbandonedCartEmail($cart), new WelcomeEmail($subscriber)] as $mail) {
            $this->assertStringContainsString('راکت کلاب', $mail->envelope()->subject);
            $html = $mail->render();
            $this->assertDoesNotMatchRegularExpression('/چیاکو|chii?aco/iu', $mail->envelope()->subject.$html, $mail::class);
        }
    }

    public function test_no_sms_email_or_telegram_text_names_the_sister_shop(): void
    {
        $files = Finder::create()->files()->name('*.php')
            ->in([app_path('Console'), app_path('Mail'), app_path('Services'), app_path('Http/Controllers/Auth'), resource_path('views/emails')])
            ->append([app_path('Http/Controllers/SubscriberController.php'), app_path('Http/Controllers/Admin/SmsController.php')]);

        foreach ($files as $file) {
            $this->assertStringNotContainsString('چیاکو', file_get_contents((string) $file), (string) $file);
        }
    }

    public function test_the_maintenance_page_does_not_send_shoppers_to_the_sister_shop(): void
    {
        $html = view('errors.503')->render();

        $this->assertDoesNotMatchRegularExpression('#(instagram\.com|t\.me)/chii?aco#i', $html);
        $this->assertStringContainsString('Racket Club', $html);
    }
}
