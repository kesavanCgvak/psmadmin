<?php

namespace Tests\Feature;

use App\Models\EmailTemplate;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class MailTestEndpointTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        config(['mail.default' => 'array']);
        config(['mail.logo_url' => 'https://example.com/images/logo-white.png']);
        $this->app->forgetInstance('mail.manager');
        $this->app->forgetInstance('mailer');
    }

    public function test_mail_test_endpoint_sends_branded_html_and_keeps_the_response_shape(): void
    {
        $body = file_get_contents(resource_path('views/emails/test-email.blade.php'));
        $this->assertIsString($body);

        EmailTemplate::updateOrCreate(
            ['name' => 'test-email'],
            [
                'subject' => 'PSM Test Email',
                'body' => $body,
                'variables' => ['test_email', 'sent_at', 'mail_config', 'current_year'],
                'description' => 'Test email for mail configuration',
                'is_active' => true,
            ]
        );

        $response = $this->postJson('/api/mail/test', [
            'email' => 'dev@example.com',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Test email sent successfully')
            ->assertJsonPath('data.to', 'dev@example.com')
            ->assertJsonPath('data.subject', 'Test Email - Mail Configuration Test')
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    'to',
                    'subject',
                    'sent_at',
                    'mail_config' => ['driver', 'from_address', 'from_name'],
                ],
            ]);

        $transport = Mail::getSymfonyTransport();
        $this->assertTrue(method_exists($transport, 'messages'));
        $messages = $transport->messages();
        $messages = $messages instanceof Collection ? $messages->all() : array_values($messages);
        $this->assertCount(1, $messages);

        $html = $messages[0]->getOriginalMessage()->getHtmlBody();
        $this->assertIsString($html);
        $this->assertStringContainsString('src="https://example.com/images/logo-white.png"', $html);
        $this->assertStringContainsString('alt="Pro Subrental Marketplace"', $html);
        $this->assertStringContainsString('width="200"', $html);
        $this->assertStringContainsString('height="51"', $html);
        $this->assertStringContainsString('width: 200px; max-width: 100%; height: auto;', $html);
        $this->assertStringContainsString('>Test Email</h1>', $html);
        $this->assertStringContainsString('Mail Configuration Test', $html);
        $this->assertStringContainsString('dev@example.com', $html);
        $this->assertStringContainsString('If you receive this email, your SMTP/mail settings are configured correctly!', $html);
        $this->assertSame(1, substr_count($html, 'width="200"'));
        $this->assertSame(1, substr_count($html, 'height="51"'));
    }
}
