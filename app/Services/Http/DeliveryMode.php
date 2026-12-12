<?php

declare(strict_types=1);

namespace App\Services\Http;

enum DeliveryMode: string
{
    case CachedBytes = 'cached_bytes';
    case StreamHtml = 'stream_html';
    case StreamJson = 'stream_json';
    case Ndjson = 'ndjson';
    case Sse = 'sse';
    case MediaRange = 'media_range';
    case NoBody = 'no_body';
}
