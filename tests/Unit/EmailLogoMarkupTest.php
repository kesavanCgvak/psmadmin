<?php

namespace Tests\Unit;

use App\Support\EmailLogoMarkup;
use Tests\TestCase;

class EmailLogoMarkupTest extends TestCase
{
    public function test_logo_tag_gains_explicit_dimensions_without_changing_source_or_surrounding_html(): void
    {
        $html = <<<'HTML'
<p>Custom admin greeting for {{ $provider_contact_name }}</p>
<img src="{{ asset('images/logo-white.png') }}" alt="Pro Subrental Marketplace"
    style="max-width: 200px; height: auto; display: block; margin: 0 auto;">
<p>Please review {{ $rental_name }}.</p>
<img src="https://example.com/other.png" alt="Equipment" style="max-width: 200px;">
HTML;

        $updated = EmailLogoMarkup::apply($html);

        $this->assertStringContainsString('<p>Custom admin greeting for {{ $provider_contact_name }}</p>', $updated);
        $this->assertStringContainsString('<p>Please review {{ $rental_name }}.</p>', $updated);
        $this->assertStringContainsString(
            '<img src="https://example.com/other.png" alt="Equipment" style="max-width: 200px;">',
            $updated
        );
        $this->assertStringContainsString(
            'src="{{ asset(\'images/logo-white.png\') }}" alt="Pro Subrental Marketplace" width="200" height="51"',
            $updated
        );
        $this->assertStringContainsString('width: 200px; max-width: 100%; height: auto;', $updated);
        $this->assertSame(1, substr_count($updated, 'width="200"'));
        $this->assertSame(1, substr_count($updated, 'height="51"'));
        $this->assertSame($updated, EmailLogoMarkup::apply($updated));
    }

    public function test_registration_source_and_existing_alt_text_stay_intact(): void
    {
        $html = '<img src="{{ config(\'mail.logo_url\') ?? asset(\'images/logo-white.png\') }}" alt="prosubmarket.com" style="max-width: 200px; height: auto;">';

        $updated = EmailLogoMarkup::apply($html);

        $this->assertStringContainsString(
            'src="{{ config(\'mail.logo_url\') ?? asset(\'images/logo-white.png\') }}"',
            $updated
        );
        $this->assertStringContainsString('alt="prosubmarket.com"', $updated);
        $this->assertStringContainsString('width="200"', $updated);
        $this->assertStringContainsString('height="51"', $updated);
        $this->assertSame(1, substr_count($updated, 'width='));
        $this->assertSame(1, substr_count($updated, 'height='));
    }

    public function test_logo_url_variable_and_extra_image_style_are_preserved(): void
    {
        $html = '<img src="{{ $logo_url }}" alt="Pro Subrental Marketplace" style="max-width: 200px; height: auto; outline: none;">';

        $updated = EmailLogoMarkup::apply($html);

        $this->assertStringContainsString('src="{{ $logo_url }}"', $updated);
        $this->assertStringContainsString('outline: none;', $updated);
        $this->assertStringContainsString('width="200"', $updated);
        $this->assertStringContainsString('height="51"', $updated);
        $this->assertStringNotContainsString('max-width: 200px', $updated);
        $this->assertSame($updated, EmailLogoMarkup::apply($updated));
    }

    public function test_hiretrack_blade_renders_explicit_logo_dimensions(): void
    {
        $html = view('emails.hireTrackRentalRequest', [
            'provider_contact_name' => 'David',
            'rental_name' => 'Stage package',
            'from_date' => '2026-12-01',
            'to_date' => '2026-12-03',
            'shipping_method' => 'Delivery',
            'delivery_address' => '1 Main St',
            'user_name' => 'Alex',
            'user_company' => 'North Rentals',
            'global_message_section' => '',
            'offer_requirements_section' => '',
            'private_message_section' => '',
            'csv_note' => '',
            'skipped_products_section' => '',
            'current_year' => '2026',
        ])->render();

        $this->assertMatchesRegularExpression('#src="https?://[^"]+/images/logo-white\.png"#', $html);
        $this->assertStringContainsString('width="200"', $html);
        $this->assertStringContainsString('height="51"', $html);
        $this->assertStringContainsString('width: 200px; max-width: 100%; height: auto;', $html);
        $this->assertStringNotContainsString('max-width: 200px', $html);
        $this->assertStringContainsString('David', $html);
    }

    public function test_chat_blade_renders_explicit_logo_dimensions(): void
    {
        $html = view('emails.chat_message_received', [
            'recipient_name' => 'David',
            'sender_name' => 'Greg',
            'sender_company_name' => 'Navigator Systems',
            'preview' => 'Can you cover this call?',
            'conversation_url' => 'https://example.com/chat/1',
            'current_year' => '2026',
        ])->render();

        $this->assertStringContainsString('width="200"', $html);
        $this->assertStringContainsString('height="51"', $html);
        $this->assertStringContainsString('width: 200px; max-width: 100%; height: auto;', $html);
        $this->assertStringContainsString('images/logo-white.png', $html);
        $this->assertStringNotContainsString('max-width: 200px', $html);
    }
}
