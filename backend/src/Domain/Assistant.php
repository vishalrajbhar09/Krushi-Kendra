<?php

declare(strict_types=1);

namespace KrushiKendra\Domain;

use KrushiKendra\ShopContext;
use PDO;

/**
 * EN/HI keyword-parsed enquiry assistant returning structured stock, expiry, price, and Udhaar cards.
 */
final class Assistant
{
    /**
     * @return array{cards: array<int, array<string, mixed>>, reply_text: string, stale: bool, available: bool}
     */
    public static function answerEnquiry(PDO $pdo, ShopContext $ctx, string $question, string $lang = 'en'): array
    {
        $q = trim($question);
        $isHi = strtolower(trim($lang)) === 'hi';
        if ($q === '') {
            return [
                'cards' => [],
                'reply_text' => $isHi ? 'कृपया उत्पाद, एक्सपायरी या उधार के बारे में पूछें।' : 'Ask about product stock, price, near-expiry batches, or farmer Udhaar.',
                'stale' => false,
                'available' => false,
            ];
        }

        $lower = mb_strtolower($q);

        // 1. Udhaar intent
        if (self::containsAny($lower, ['udhaar', 'udhar', 'credit', 'balance', 'due', 'उधार', 'बकाया', 'खाता'])) {
            $cleaned = self::stripStopWords($q, ['udhaar', 'udhar', 'credit', 'balance', 'due', 'status', 'of', 'for', 'का', 'उधार', 'बकाया', 'खाता']);
            $farmers = Crm::listFarmers($pdo, $ctx, $cleaned !== '' ? $cleaned : null, null, 5)['items'];
            if ($farmers !== []) {
                $cards = array_map(static fn (array $f): array => [
                    'type' => 'udhaar',
                    'farmer_id' => $f['farmer_id'],
                    'title' => $f['name'],
                    'village' => $f['village'],
                    'mobile' => $f['mobile'],
                    'udhaar_balance' => (float) $f['udhaar_balance'],
                    'credit_limit' => (float) $f['credit_limit'],
                    'credit_hold' => ((int) $f['credit_hold']) === 1,
                ], $farmers);
                $top = $cards[0];
                $reply = $isHi
                    ? sprintf('%s पर उधार ₹%.2f है (सीमा ₹%.2f)।', $top['title'], $top['udhaar_balance'], $top['credit_limit'])
                    : sprintf('%s has Udhaar balance ₹%.2f (limit ₹%.2f).', $top['title'], $top['udhaar_balance'], $top['credit_limit']);

                return ['cards' => $cards, 'reply_text' => $reply, 'stale' => false, 'available' => true];
            }
        }

        // 2. Expiry intent
        if (self::containsAny($lower, ['expiry', 'expire', 'near expiry', 'expired', 'एक्सपायरी', 'खराब', 'मियाद'])) {
            $near = Inventory::nearExpiryBatches($pdo, $ctx, 45);
            if ($near !== []) {
                $cards = array_map(static fn (array $b): array => [
                    'type' => 'expiry',
                    'batch_id' => $b['batch_id'],
                    'product_name' => $b['product_name'],
                    'batch_no' => $b['batch_no'],
                    'expiry_date' => $b['expiry_date'],
                    'days_to_expiry' => (int) $b['days_to_expiry'],
                    'qty_on_hand' => (int) $b['qty_on_hand'],
                ], array_slice($near, 0, 5));
                $reply = $isHi
                    ? sprintf('45 दिनों के भीतर एक्सपायर होने वाले %d बैच मिले।', count($near))
                    : sprintf('Found %d batch(es) expiring within 45 days.', count($near));

                return ['cards' => $cards, 'reply_text' => $reply, 'stale' => false, 'available' => true];
            }
        }

        // 3. Stock / price intent
        $isPriceOnly = self::containsAny($lower, ['price', 'rate', 'mrp', 'भाव', 'दाम', 'कीमत'])
            && !self::containsAny($lower, ['stock', 'qty', 'available', 'स्टॉक', 'कितना']);
        $prodQuery = self::stripStopWords($q, ['stock', 'price', 'rate', 'mrp', 'available', 'check', 'show', 'what', 'is', 'of', 'स्टॉक', 'भाव', 'दाम', 'कीमत', 'कितना', 'है']);
        $products = Inventory::searchProducts($pdo, $ctx, $prodQuery !== '' ? $prodQuery : $q, null, null, 5)['items'];

        if ($products !== []) {
            $cards = array_map(static fn (array $p): array => [
                'type' => $isPriceOnly ? 'price' : 'stock',
                'product_id' => $p['product_id'],
                'name' => $p['name'],
                'brand' => $p['brand'],
                'unit' => $p['unit'],
                'stock_qty' => (int) $p['stock_qty'],
                'sale_price' => (float) $p['sale_price'],
                'mrp' => (float) $p['mrp'],
                'gst_rate' => (float) $p['gst_rate'],
                'nearest_expiry' => $p['nearest_expiry'],
            ], $products);
            $top = $cards[0];
            $reply = $isHi
                ? sprintf('%s: स्टॉक %d %s, विक्रय मूल्य ₹%.2f।', $top['name'], $top['stock_qty'], $top['unit'], $top['sale_price'])
                : sprintf('%s: %d %s in stock at ₹%.2f.', $top['name'], $top['stock_qty'], $top['unit'], $top['sale_price']);

            return ['cards' => $cards, 'reply_text' => $reply, 'stale' => false, 'available' => true];
        }

        return [
            'cards' => [],
            'reply_text' => $isHi
                ? 'इस प्रश्न के लिए कोई मिलान डेटा नहीं मिला। कृपया उत्पाद या किसान का नाम लिखकर खोजें।'
                : 'No matching shop record found. Please verify the product or farmer name and try again.',
            'stale' => false,
            'available' => false,
        ];
    }

    /**
     * @param array<int, string> $needles
     */
    private static function containsAny(string $haystack, array $needles): bool
    {
        foreach ($needles as $n) {
            if (str_contains($haystack, $n)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<int, string> $stopWords
     */
    private static function stripStopWords(string $input, array $stopWords): string
    {
        $words = preg_split('/\s+/u', trim($input)) ?: [];
        $kept = [];
        foreach ($words as $w) {
            if (!in_array(mb_strtolower($w), $stopWords, true)) {
                $kept[] = $w;
            }
        }
        return trim(implode(' ', $kept));
    }
}
