<?php

namespace App\Console\Commands;

use App\Models\ScrapePage;
use Illuminate\Console\Command;

class RecoverScrapePage extends Command
{
    protected $signature = 'scrape:recover {id : Interrupted page ID}';

    protected $description = 'Return an interrupted processing page to pending';

    public function handle(): int
    {
        $page = ScrapePage::query()->find($this->argument('id'));
        if (!$page) {
            $this->error('Page not found.');

            return self::FAILURE;
        }

        if ($page->status !== 'processing') {
            $this->error('Only processing pages can be recovered.');

            return self::FAILURE;
        }

        // Avoid resetting a page that was updated after we loaded it.
        $updated = ScrapePage::query()
            ->whereKey($page->id)
            ->where('status', 'processing')
            ->where('updated_at', $page->getRawOriginal('updated_at'))
            ->update([
                'status'       => 'pending',
                'last_error'   => 'Manually recovered interrupted processing.',
                'processed_at' => null,
                'updated_at'   => now(),
            ]);

        if ($updated === 0) {
            $this->error('Page changed. Check its status again.');

            return self::FAILURE;
        }

        $this->info("Page {$page->id} returned to pending.");

        return self::SUCCESS;
    }
}