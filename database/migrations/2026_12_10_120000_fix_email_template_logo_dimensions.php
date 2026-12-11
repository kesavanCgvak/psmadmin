<?php

use App\Support\EmailLogoMarkup;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Rewrite only PSM logo <img> tags inside stored email HTML.
     * Subjects, placeholders, and the rest of each body are left unchanged.
     */
    public function up(): void
    {
        $this->rewriteLogoTags(revert: false);
    }

    /**
     * Restore the previous max-width-only logo style.
     */
    public function down(): void
    {
        $this->rewriteLogoTags(revert: true);
    }

    private function rewriteLogoTags(bool $revert): void
    {
        if (! DB::getSchemaBuilder()->hasTable('email_templates')) {
            return;
        }

        DB::table('email_templates')
            ->where(function ($query): void {
                $query->where('body', 'like', '%logo-white.png%')
                    ->orWhere('body', 'like', '%$logo_url%');
            })
            ->orderBy('id')
            ->select(['id', 'body'])
            ->get()
            ->each(function (object $template) use ($revert): void {
                $body = (string) $template->body;
                $updated = $revert ? EmailLogoMarkup::revert($body) : EmailLogoMarkup::apply($body);

                if ($updated === $body) {
                    return;
                }

                DB::table('email_templates')
                    ->where('id', $template->id)
                    ->update([
                        'body' => $updated,
                        'updated_at' => now(),
                    ]);
            });
    }
};
