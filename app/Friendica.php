<?php
/**
 * @package App
 * @author Abysim <abysim@whitelion.me>
 */

namespace App;

use App\Helpers\TelegramVideo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

class Friendica extends Social
{

    /**
     * @inheritDoc
     */
    public function post(
        array $textData = [],
        array $media = [],
        mixed $reply = null,
        mixed $root = null,
        mixed $quote = null
    ): ?object {
        // Friendica shows a video from its address.
        foreach ($media as $key => $item) {
            if (static::isVideo($item)) {
                $media[$key]['url'] = TelegramVideo::publish($item);
            }
        }
        $refused = array_filter($media, static fn ($item) => static::isVideo($item) && empty($item['url']));
        [$textData, $media] = $this->linkVideos($textData, $media, array_keys($refused));

        $data = [
            'key' => config('friendica.key'),
            'type' => empty($media) ? 'status' : 'photo',
            'msg' => $textData['text'] ?? '',
            'date' =>  Carbon::now()->toISOString(),
            'app' => 'Telegram',
        ];

        if (!empty($cat)) {
            $data['cat'] = $cat;
        }

        $count = 0;
        foreach ($media as $item) {
            if (empty($item['url'])) {
                continue;
            }

            if ($count == 0) {
                $data['msg'] .= "\n\n";
            }

            if (static::isVideo($item)) {
                $data['msg'] .= '[video]' . $item['url'] . '[/video]';
            } elseif (!empty($item['text'])) {
                $data['msg'] .= '[img=' . $item['url'] . ']' . $item['text'] . '[/img]';
            } else {
                $data['msg'] .= '[img]' . $item['url'] . '[/img]';
            }

            $count++;
        }

        return Http::asForm()->post(config('friendica.url'), $data)->object();
    }
}
