<?php
declare(strict_types=1);

namespace DroploPay;

/**
 * DroploPay PHP SDK
 * https://github.com/droplopay/droplopay-php
 */
class DroploPay
{
    private string $baseUrl;
    private string $apiKey;
    private int $timeout;

    /**
     * @param string $baseUrl Your panel address, e.g. https://yourname.droplo.online
     * @param string $apiKey  Panel → Developers → API Keys
     */
    public function __construct(string $baseUrl, string $apiKey, int $timeout = 30)
    {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->apiKey  = $apiKey;
        $this->timeout = $timeout;
    }

    /**
     * Create a payment and get the payment page URL.
     *
     * Required: full_name, email, amount, redirect_url, cancel_url
     * Optional: metadata (array), webhook_url, return_type (GET|POST)
     *
     * @return array ['status' => true, 'payment_url' => '...']
     */
    public function createCharge(array $data): array
    {
        foreach (['full_name', 'email', 'amount', 'redirect_url', 'cancel_url'] as $field) {
            if (!isset($data[$field]) || $data[$field] === '') {
                throw new DroploPayException("Missing required field: {$field}");
            }
        }
        $data['amount'] = (string)$data['amount'];

        $res = $this->request('checkout-v2', $data);
        if (empty($res['payment_url'])) {
            throw new DroploPayException($res['message'] ?? 'Payment URL not returned', 0, $res);
        }
        return $res;
    }

    /**
     * Check a payment by its invoice_id.
     * Always call this before marking an order as paid.
     *
     * @return array status (COMPLETED|PENDING|ERROR), amount, payment_method, transaction_id, metadata ...
     */
    public function verifyPayment(string $invoiceId): array
    {
        return $this->request('verify-payment', ['invoice_id' => $invoiceId]);
    }

    /** true only when the payment is COMPLETED */
    public function isPaid(string $invoiceId): bool
    {
        $res = $this->verifyPayment($invoiceId);
        return strtoupper((string)($res['status'] ?? '')) === 'COMPLETED';
    }

    /**
     * Read invoice_id from a webhook or a redirect back to your site.
     * Never trust the payload itself: pass the id to verifyPayment().
     */
    public static function invoiceIdFromRequest(): ?string
    {
        $raw = file_get_contents('php://input');
        $json = $raw ? json_decode($raw, true) : null;
        $id = $json['invoice_id'] ?? $_POST['invoice_id'] ?? $_GET['invoice_id'] ?? null;
        if (!is_string($id)) return null;
        $id = preg_replace('/[^A-Za-z0-9_-]/', '', $id);
        return $id !== '' ? $id : null;
    }

    /** API call */
    private function request(string $endpoint, array $body): array
    {
        if (!function_exists('curl_init')) {
            throw new DroploPayException('PHP cURL extension is required');
        }
        $ch = curl_init($this->baseUrl . '/api/' . $endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Accept: application/json',
                'DROPLOPAY-API-KEY: ' . $this->apiKey,
            ],
            CURLOPT_POSTFIELDS     => json_encode($body),
        ]);
        $raw  = curl_exec($ch);
        $err  = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($raw === false) {
            throw new DroploPayException('Connection failed: ' . $err);
        }
        $data = json_decode((string)$raw, true);
        if (!is_array($data)) {
            throw new DroploPayException('Invalid response from server (HTTP ' . $code . ')');
        }
        if ($code >= 400 || (isset($data['status']) && $data['status'] === false)) {
            throw new DroploPayException($data['message'] ?? ('Request failed (HTTP ' . $code . ')'), $code, $data);
        }
        return $data;
    }
}

class DroploPayException extends \Exception
{
    private array $response;

    public function __construct(string $message, int $code = 0, array $response = [])
    {
        parent::__construct($message, $code);
        $this->response = $response;
    }

    /** Full API response (if any) */
    public function getResponse(): array
    {
        return $this->response;
    }
}
