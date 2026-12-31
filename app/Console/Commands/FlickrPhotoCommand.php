<?php

namespace App\Console\Commands;

use App\Http\Controllers\FlickrPhotoController;
use Illuminate\Console\Command;

class FlickrPhotoCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'flickr-photo';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Load news and process Flickr photos (publishing is flickr-photo:publish)';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        app(FlickrPhotoController::class)->process(false);
    }
}
