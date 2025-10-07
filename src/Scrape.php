<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use GuzzleHttp\Client;
use Symfony\Component\DomCrawler\Crawler;

final class MagpieScraper
{
    private const BASE_URL = 'https://www.magpiehq.com/developer-challenge/smartphones';
    private const MAX_PAGES = 20;
    private Client $http;

    public function __construct(?Client $client = null)
    {
        $this->http = $client ?? new Client([
            'headers' => [
                'User-Agent' => 'MagpieScraper/1.0',
                'Accept'     => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            ],
            'timeout' => 20,
             'verify'  => 'E:/php/certs/cacert.pem', 
        ]);
    }

    public function run(): array
    {
        $all = [];
        $seen = []; 

        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $url = $page === 1 ? self::BASE_URL : self::BASE_URL . '?page=' . $page;
            $html = (string)$this->http->get($url)->getBody();
            $crawler = new Crawler($html);

            
            $cards = $crawler->filter('.product, .product-item, .productCard, .card, .tile, article, li')
                ->reduce(fn(Crawler $n) => $n->filter('h1,h2,h3')->count() > 0 && mb_strpos($n->text('', false), '£') !== false);

            
            if ($cards->count() === 0) {
                $cards = $crawler->filter('h3')->ancestors();
            }

            if ($cards->count() === 0) {
                
                break;
            }

            $pageProducts = [];
            $cards->each(function(Crawler $card) use (&$pageProducts) {
                $title = trim($card->filter('h1,h2,h3')->first()->text('', false));
                $img   = $card->filter('img')->first();
                $imageUrl = $img->count() ? $this->absUrl($img->attr('src') ?? '') : '';
                $text  = preg_replace('/\s+/', ' ', trim($card->text('', false)));

                $price = $this->parsePrice($text);
                [$availabilityText, $isAvailable] = $this->parseAvailability($text);
                [$shippingText, $shippingDate] = $this->parseShipping($text);

                $capacityMB = $this->parseCapacityMB($title.' '.$text);
                $colour     = $this->parseColour($title.' '.$text);

                $pageProducts[] = [
                    'title'            => $title,
                    'price'            => $price,
                    'imageUrl'         => $imageUrl,
                    'capacityMB'       => $capacityMB,
                    'colour'           => $colour,
                    'availabilityText' => $availabilityText,
                    'isAvailable'      => $isAvailable,
                    'shippingText'     => $shippingText,
                    'shippingDate'     => $shippingDate,
                ];
            });

            
            $pageProducts = array_values(array_filter($pageProducts, fn($p) => ($p['title'] ?? '') !== '' && isset($p['price'])));

            
            foreach ($pageProducts as $p) {
                $key = mb_strtolower(trim($p['title'])) . '|' . mb_strtolower(trim($p['colour'] ?? ''));
                if (isset($seen[$key])) continue;
                $seen[$key] = true;
                $all[] = $p;
            }

            
            $hasNext = $crawler->filter('a')->reduce(
                fn(Crawler $a) => trim($a->text('', false)) === (string)($page + 1)
            )->count() > 0;
            if (!$hasNext) break;
        }

        return $all;
    }

    private function absUrl(string $src): string
    {
        if ($src === '') return '';
        if (str_starts_with($src, 'http://') || str_starts_with($src, 'https://')) return $src;
        return 'https://www.magpiehq.com/' . ltrim($src, '/');
    }

    private function parsePrice(string $text): ?float
    {
        if (preg_match('/£\s*([0-9]{1,3}(?:,[0-9]{3})*(?:\.[0-9]{2})|[0-9]+(?:\.[0-9]{2})?)/u', $text, $m)) {
            return (float)str_replace(',', '', $m[1]);
        }
        return null;
    }

    private function parseAvailability(string $text): array
    {
        $availabilityText = '';
        if (preg_match('/Availability:\s*([^\n\r]+)/i', $text, $m)) {
            $availabilityText = trim($m[1]);
        } elseif (stripos($text, 'In Stock') !== false) {
            $availabilityText = 'In Stock';
        } elseif (stripos($text, 'Out of Stock') !== false) {
            $availabilityText = 'Out of Stock';
        }
        $isAvailable = stripos($availabilityText, 'In Stock') !== false;
        return [$availabilityText, $isAvailable];
    }

    private function parseShipping(string $text): array
    {
        $shippingText = '';
        foreach (['Delivery by','Delivers','Available on','Free Delivery','Delivery from','Order within','Free Shipping'] as $needle) {
            $pos = stripos($text, $needle);
            if ($pos !== false) {
                $shippingText = trim(substr($text, $pos, 120));
                break;
            }
        }
        $shippingText = preg_replace('/\s+/', ' ', $shippingText);
        $shippingDate = $this->extractDate($shippingText);
        return [$shippingText, $shippingDate];
    }

    private function extractDate(string $text): ?string
    {
        if ($text === '') return null;
        if (preg_match('/\b(20[0-9]{2}-[01][0-9]-[0-3][0-9])\b/', $text, $m)) return $m[1];
        if (preg_match('/\b([0-3]?[0-9])(st|nd|rd|th)?\s+([A-Za-z]{3,})\s+(20[0-9]{2})\b/', $text, $m)) {
            $day = (int)$m[1];
            $month = $this->monthToNumber($m[3]);
            $year = (int)$m[4];
            if ($month) return sprintf('%04d-%02d-%02d', $year, $month, $day);
        }
        if (preg_match('/\b(tomorrow)\b/i', $text)) {
            return (new DateTimeImmutable('tomorrow', new DateTimeZone('Europe/London')))->format('Y-m-d');
        }
        return null;
    }

    private function monthToNumber(string $name): ?int
    {
        $map = ['jan'=>1,'january'=>1,'feb'=>2,'february'=>2,'mar'=>3,'march'=>3,'apr'=>4,'april'=>4,'may'=>5,'jun'=>6,'june'=>6,'jul'=>7,'july'=>7,'aug'=>8,'august'=>8,'sep'=>9,'sept'=>9,'september'=>9,'oct'=>10,'october'=>10,'nov'=>11,'november'=>11,'dec'=>12,'december'=>12];
        $k = strtolower($name);
        return $map[$k] ?? null;
    }

    private function parseCapacityMB(string $blob): ?int
    {
        if (preg_match('/\b([0-9]+)\s*GB\b/i', $blob, $m)) return (int)$m[1] * 1000; 
        if (preg_match('/\b([0-9]+)\s*MB\b/i', $blob, $m)) return (int)$m[1];
        return null;
    }

    private function parseColour(string $blob): string
    {
        $colours = ['black','white','red','green','blue','purple','yellow','gold','silver','grey','gray','space gray','space grey','graphite','midnight','starlight','pink','orange','coral','teal','bronze'];
        foreach ($colours as $c) {
            if (preg_match('/\b' . preg_quote($c, '/') . '\b/i', $blob)) return strtolower($c);
        }
        return 'unknown';
    }
}


$scraper = new MagpieScraper();
$products = $scraper->run();


$seen = [];
$out = [];
foreach ($products as $p) {
    $key = mb_strtolower(trim($p['title'])) . '|' . mb_strtolower(trim($p['colour'] ?? ''));
    if (isset($seen[$key])) continue;
    $seen[$key] = true;

    $out[] = [
        'title'            => (string)($p['title'] ?? ''),
        'price'            => isset($p['price']) ? (float)$p['price'] : null,
        'imageUrl'         => (string)($p['imageUrl'] ?? ''),
        'capacityMB'       => isset($p['capacityMB']) ? (int)$p['capacityMB'] : null,
        'colour'           => (string)($p['colour'] ?? 'unknown'),
        'availabilityText' => (string)($p['availabilityText'] ?? ''),
        'isAvailable'      => (bool)($p['isAvailable'] ?? false),
        'shippingText'     => (string)($p['shippingText'] ?? ''),
        'shippingDate'     => $p['shippingDate'] ?? null,
    ];
}

$file = __DIR__ . '/../output.json';
file_put_contents($file, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
echo "Wrote " . count($out) . " products to output.json\n";
