<?php

namespace App\Console\Commands;

use App\Http\Controllers\FlickrPhotoController;
use Illuminate\Console\Command;

class FlickrPhotoPublishCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'flickr-photo:publish';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Publish the next Flickr photo if it is time for one';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        app(FlickrPhotoController::class)->publishNext();
    }
}
