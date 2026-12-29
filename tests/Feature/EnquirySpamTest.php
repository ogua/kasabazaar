<?php

namespace Tests\Feature;

use App\Filament\Actions\SpamActions;
use App\Filament\Resources\ContactMessageResource;
use App\Filament\Resources\ContactMessageResource\Pages\ListContactMessages;
use App\Filament\Resources\ContactMessageResource\Pages\ViewContactMessage;
use App\Filament\Resources\CustomerFeedbackResource\Pages\ListCustomerFeedback;
use App\Jobs\Middleware\RetryOnlyMail;
use App\Models\Branch;
use App\Models\ContactMessage;
use App\Models\CustomerFeedback;
use App\Models\Shipment;
use App\Models\User;
use App\Notifications\Channels\SmsChannel;
use App\Notifications\ShipmentAlert;
use App\Notifications\WebsiteEnquiryReceived;
use App\Services\EnquirySpamFilter;
use Filament\Facades\Filament;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Tests\TestCase;
use Throwable;

/**
 * Spam on the public forms is kept for staff but not emailed, and a queued email survives
 * a passing mail-server fault without a text ever being sent twice.
 */
class EnquirySpamTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    }

    #[DataProvider('spam')]
    public function test_spam_is_kept_with_a_reason_but_not_emailed(array $fields, string $reason): void
    {
        Notification::fake();

        $this->send($fields)->assertOk()->assertSee('Thank you');

        $this->assertStringContainsString($reason, $this->stored()->spam_reason);
        Notification::assertNothingSent();
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function spam(): array
    {
        return [
            'hidden field filled in' => [[EnquirySpamFilter::TRAP_FIELD => 'x'], 'hidden field'],
            'posted without opening the page' => [[EnquirySpamFilter::OPENED_FIELD => null], 'Not sent from the form'],
            'made-up opening time' => [[EnquirySpamFilter::OPENED_FIELD => '1700000000'], 'Not sent from the form'],
            'link in the message' => [['message' => 'Read the news https://telegra.ph/earn-11-29'], 'link'],
            'link in the name' => [['name' => '* * * <a href="https://myxa.example/">SERVICE 24/7</a>'], 'link'],
            'link in a quote field' => [['form_type' => 'quote', 'departure' => 'www.example.org'], 'link'],
            'look-alike of our domain' => [['message' => 'See https://kasarose.com.example.org/login'], 'link'],
            'marketing pitch' => [['message' => "We can help with SEO, Local SEO, Google\r\nAds, Social Media Ads."], 'google ads'],
            'promotion list' => [['message' => '1. Facebook promotion 2. LinkedIn promotion'], 'facebook promotion'],
        ];
    }

    #[DataProvider('customers')]
    public function test_customers_get_through(array $fields): void
    {
        Notification::fake();

        $this->send($fields)->assertOk();

        $this->assertNull($this->stored()->spam_reason);
        Notification::assertSentTo(new AnonymousNotifiable, WebsiteEnquiryReceived::class);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function customers(): array
    {
        return [
            'capitals' => [['message' => 'I WANT TO SHIP FROM US TO GHANA']],
            'no message' => [['form_type' => 'quote', 'message' => null, 'ftype' => 'Ocean Freight', 'departure' => 'Phoenix', 'city_deliver' => 'Accra']],
            'asks for prices' => [['message' => 'Please send me your price list. I saw your ad on Facebook, can I pay per month?']],
            'links to our own site' => [['message' => 'My tracking page is https://www.kasarose.com/tracking?ref=KRL1 and www.kasarose.com']],
            'no space after a full stop' => [['message' => 'Two barrels.Can you collect in Ohio?My email is ama@example.com']],
        ];
    }

    public function test_a_form_sent_the_moment_the_page_opens_is_asked_to_try_again(): void
    {
        Notification::fake();

        $this->send([EnquirySpamFilter::OPENED_FIELD => EnquirySpamFilter::openedToken()])
            ->assertStatus(422)->assertSee('Please wait a few seconds');

        $this->assertDatabaseMissing('contact_messages', ['email' => 'visitor@example.com']);
    }

    public function test_suspected_feedback_is_kept_too(): void
    {
        Notification::fake();

        $this->send(['form_type' => 'feedback', 'rating' => 5, 'message' => 'Try https://example.org'])->assertOk();

        $this->assertTrue(CustomerFeedback::firstWhere('customer_email', 'visitor@example.com')->isSuspectedSpam());
        Notification::assertNothingSent();
    }

    #[DataProvider('formPages')]
    public function test_every_form_carries_the_checks_and_can_be_sent(string $route): void
    {
        Notification::fake();
        $html = $this->get(route($route))->assertOk()->getContent();

        $this->assertStringContainsString('name="'.EnquirySpamFilter::TRAP_FIELD.'"', $html);
        $this->assertSame(1, preg_match('/name="'.EnquirySpamFilter::OPENED_FIELD.'" value="([^"]+)"/', $html, $match));

        $this->travel(10)->seconds();
        $this->send([EnquirySpamFilter::OPENED_FIELD => $match[1], EnquirySpamFilter::TRAP_FIELD => ''])->assertOk();
        $this->assertNull($this->stored()->spam_reason);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function formPages(): array
    {
        return [
            'contact' => ['contact-us'],
            'quote' => ['quote'],
            'feedback' => ['our-feeback'],
            'estimator' => ['tools.shipping-estimator'],
        ];
    }

    public function test_staff_see_held_messages_on_their_own_tab_and_can_release_them(): void
    {
        $this->signInAsAdmin();
        $badge = (int) ContactMessageResource::getNavigationBadge();
        $genuine = $this->message();
        $held = $this->message(['spam_reason' => 'Contains a link to another website']);

        $this->assertSame($badge + 1, (int) ContactMessageResource::getNavigationBadge());

        Livewire::test(ListContactMessages::class)
            ->assertCanSeeTableRecords([$genuine])
            ->assertCanNotSeeTableRecords([$held])
            ->set('activeTab', 'spam')
            ->assertCanSeeTableRecords([$held])
            ->assertCanNotSeeTableRecords([$genuine])
            ->assertSee('Contains a link to another website')
            ->callTableAction('toggleSpam', $held);
        $this->assertNull($held->refresh()->spam_reason);

        Livewire::test(ListContactMessages::class)->callTableBulkAction('markSpam', [$genuine, $held]);
        $this->assertSame(SpamActions::STAFF_REASON, $genuine->refresh()->spam_reason);

        Livewire::test(ViewContactMessage::class, ['record' => $genuine->id])->assertSee(SpamActions::STAFF_REASON);

        Livewire::test(ListContactMessages::class)->set('activeTab', 'spam')->callTableBulkAction('markNotSpam', [$genuine]);
        $this->assertNull($genuine->refresh()->spam_reason);

        Livewire::test(ListCustomerFeedback::class)->set('activeTab', 'spam')->assertSuccessful();
    }

    public function test_emails_are_queued_with_retries_and_each_channel_knows_its_own_rule(): void
    {
        Queue::fake();

        Notification::route('mail', 'team@example.com')->notify($this->enquiry());

        Queue::assertPushed(SendQueuedNotifications::class, fn (SendQueuedNotifications $job): bool => $job->tries === 5
            && $job->backoff() === [60, 300, 900, 1800]
            && $job->middleware[0] instanceof RetryOnlyMail && $job->middleware[0]->channel === 'mail');

        $alert = new ShipmentAlert(new Shipment, 'created');
        $this->assertSame(5, $alert->tries);
        $this->assertSame(SmsChannel::class, $alert->middleware(new AnonymousNotifiable, SmsChannel::class)[0]->channel);
    }

    #[DataProvider('failures')]
    public function test_only_a_passing_mail_fault_is_tried_again(string $channel, Throwable $error, bool $retried): void
    {
        $queueJob = $this->createMock(Job::class);
        $queueJob->method('attempts')->willReturn(1);
        $queueJob->expects($retried ? $this->never() : $this->once())->method('fail')->with($error);
        $job = (new SendQueuedNotifications(new AnonymousNotifiable, $this->enquiry(), [$channel]))->setJob($queueJob);

        $thrown = null;
        try {
            (new RetryOnlyMail($channel))->handle($job, fn () => throw $error);
        } catch (Throwable $thrown) {
        }

        $this->assertSame($retried ? $error : null, $thrown);
    }

    /**
     * @return array<string, array{string, Throwable, bool}>
     */
    public static function failures(): array
    {
        return [
            'connection dropped' => ['mail', new TransportException('Connection has been closed unexpectedly.'), true],
            'empty answer' => ['mail', new UnexpectedResponseException('got empty code'), true],
            'server busy' => ['mail', new UnexpectedResponseException('try later', 451), true],
            'refused as spam' => ['mail', new UnexpectedResponseException('Spam message rejected', 554), false],
            'a bug, not the mail server' => ['mail', new RuntimeException('oops'), false],
            'text message' => [SmsChannel::class, new RuntimeException('timed out'), false],
        ];
    }

    public function test_a_text_is_never_attempted_twice(): void
    {
        $queueJob = $this->createMock(Job::class);
        $queueJob->method('attempts')->willReturn(2);
        $queueJob->expects($this->once())->method('fail');
        $job = (new SendQueuedNotifications(new AnonymousNotifiable, $this->enquiry(), [SmsChannel::class]))->setJob($queueJob);

        (new RetryOnlyMail(SmsChannel::class))->handle($job, fn () => $this->fail('The text was sent again.'));
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function send(array $fields): TestResponse
    {
        return $this->post(route('website.enquiries.store'), array_filter([
            'form_type' => 'contact',
            'name' => 'Ama Owusu',
            'email' => 'visitor@example.com',
            'phone' => '+16145550100',
            'message' => 'Two barrels to Kumasi, please.',
            EnquirySpamFilter::OPENED_FIELD => Crypt::encryptString((string) now()->subMinute()->getTimestamp()),
            ...$fields,
        ], fn (mixed $value): bool => $value !== null));
    }

    private function stored(): ContactMessage
    {
        return ContactMessage::where('email', 'visitor@example.com')->sole();
    }

    private function enquiry(): WebsiteEnquiryReceived
    {
        return new WebsiteEnquiryReceived('Contact Message', ['name' => 'Ama', 'email' => 'ama@example.com', 'phone' => '1', 'sms_opt_in' => false, 'message' => 'Hi'], []);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function message(array $attributes = []): ContactMessage
    {
        return ContactMessage::create([
            'name' => 'Kofi', 'email' => Str::random(8).'@example.com', 'subject' => 'Contact Message', 'message' => 'Hello', 'status' => 'pending', ...$attributes,
        ]);
    }

    private function signInAsAdmin(): void
    {
        $branch = Branch::create([
            'name' => 'Spam Test Branch', 'slug' => 'spam-'.Str::random(8), 'country' => 'USA', 'state' => 'Ohio',
            'address' => '1 Test Street', 'email' => 'spam-'.Str::random(6).'@example.com', 'phone' => '0200000000',
        ]);
        $role = Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
        foreach (['contact::message', 'customer::feedback'] as $resource) {
            foreach (['view_any', 'view', 'update'] as $ability) {
                $role->givePermissionTo(Permission::firstOrCreate(['name' => "{$ability}_{$resource}", 'guard_name' => 'web']));
            }
        }
        $admin = User::factory()->create(['status' => 'active']);
        $admin->assignRole($role);
        $admin->branches()->attach($branch);
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($branch);
    }
}
