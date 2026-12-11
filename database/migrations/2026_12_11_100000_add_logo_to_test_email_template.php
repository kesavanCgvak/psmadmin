<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const LOGO_IMG = <<<'HTML'
<img src="{{ $logo_url }}" alt="Pro Subrental Marketplace"
                    width="200" height="51"
                    style="width: 200px; max-width: 100%; height: auto; display: block; margin: 0 auto; border: 0;">
HTML;

    /**
     * Insert the PSM logo into the stored test-email header only.
     * The rest of the template, including any administrator edits, stays in place.
     */
    public function up(): void
    {
        if (! Schema::hasTable('email_templates')) {
            return;
        }

        $template = DB::table('email_templates')->where('name', 'test-email')->first();
        if ($template === null || ! is_string($template->body) || $this->hasLogo($template->body)) {
            return;
        }

        $updated = $this->insertLogo($template->body);
        if ($updated === $template->body) {
            return;
        }

        DB::table('email_templates')
            ->where('id', $template->id)
            ->update([
                'body' => $updated,
                'updated_at' => now(),
            ]);
    }

    /**
     * Remove only the logo image added by this migration.
     */
    public function down(): void
    {
        if (! Schema::hasTable('email_templates')) {
            return;
        }

        $template = DB::table('email_templates')->where('name', 'test-email')->first();
        if ($template === null || ! is_string($template->body)) {
            return;
        }

        $updated = preg_replace(
            '/\s*<img src="\{\{\s*\$logo_url\s*\}\}" alt="Pro Subrental Marketplace"\s*width="200" height="51"\s*style="width: 200px; max-width: 100%; height: auto; display: block; margin: 0 auto; border: 0;">/',
            '',
            $template->body,
            1
        );

        if (! is_string($updated) || $updated === $template->body) {
            return;
        }

        DB::table('email_templates')
            ->where('id', $template->id)
            ->update([
                'body' => $updated,
                'updated_at' => now(),
            ]);
    }

    private function hasLogo(string $body): bool
    {
        return str_contains($body, '$logo_url') || str_contains($body, 'logo-white.png');
    }

    private function insertLogo(string $body): string
    {
        $replacement = '$1'.self::LOGO_IMG."\n                ";
        $updated = preg_replace(
            '/(<td style="text-align: center; padding: 20px;">\s*)/',
            $replacement,
            $body,
            1,
            $count
        );

        if (is_string($updated) && $count === 1) {
            return $updated;
        }

        $updated = preg_replace(
            '/<h1\b/',
            self::LOGO_IMG."\n                ".'<h1',
            $body,
            1,
            $count
        );

        return is_string($updated) && $count === 1 ? $updated : $body;
    }
};
