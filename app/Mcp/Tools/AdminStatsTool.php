<?php

namespace App\Mcp\Tools;

use App\Filament\Widgets\FetchFunnelStats;
use App\Filament\Widgets\FetchTrendChart;
use App\Filament\Widgets\FlickrStatsOverview;
use App\Filament\Widgets\FlickrTrendChart;
use App\Filament\Widgets\NewsStatsOverview;
use App\Filament\Widgets\NewsTrendChart;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use ReflectionMethod;

#[IsReadOnly]
class AdminStatsTool extends BigCatsTool
{
    protected string $name = 'admin_stats';

    protected string $description = "The admin dashboard: the news, Flickr and content-fetching counters and the trend charts' data.";

    private const STATS = [NewsStatsOverview::class, FlickrStatsOverview::class, FetchFunnelStats::class];

    private const CHARTS = [NewsTrendChart::class, FlickrTrendChart::class, FetchTrendChart::class];

    public function handle(Request $request): Response
    {
        $call = fn (string $class, string $method) => (new ReflectionMethod($class, $method))->invoke(app($class));
        $out = [];
        foreach (self::STATS as $class) {
            $out[$call($class, 'getHeading')] = array_map(fn (Stat $s) => array_filter([
                'label' => (string) $s->getLabel(),
                'value' => (string) $s->getValue(),
                'description' => (string) $s->getDescription(),
            ], fn ($v) => $v !== ''), $call($class, 'getStats'));
        }
        foreach (self::CHARTS as $class) {
            $out[$call($class, 'getHeading') ?? class_basename($class)] = $call($class, 'getData');
        }

        return $this->json($out);
    }
}
