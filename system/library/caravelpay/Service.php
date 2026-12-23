<?php
namespace CaravelPay\OpenCart;

use CaravelPay\Connector\Api;
use CaravelPay\Connector\CheckoutStarter;
use CaravelPay\Connector\ConnectInput;
use CaravelPay\Connector\Connection;
use CaravelPay\Connector\EventLog;
use CaravelPay\Connector\Messages;
use CaravelPay\Connector\SdkApi;
use CaravelPay\Connector\Urls;
use CaravelPay\Connector\WebhookProcessor;

/**
 * Wires the connector for OpenCart. Built by the admin and catalog controllers with the registry's
 * db, log and language; tests pass a fake Api.
 */
class Service implements EventLog
{
    const VERSION = '1.2.5';
    const ROUTE = 'extension/caravelpay/payment/caravelpay';
    /** Test mode (1.2.4): the tester link from the admin page works once, within this many seconds. */
    const TESTER_LINK_TTL = 3600;
    /** Test mode (1.2.4): a storefront session opened through the tester link stays a tester this long. */
    const TESTER_SESSION_TTL = 86400;

    /** @var Store */
    public $store;
    /** @var Connection */
    public $connection;
    /** @var Messages */
    public $messages;
    /** @var Logger */
    public $logger;

    /**
     * @param object        $db       OpenCart db.
     * @param string        $prefix   DB_PREFIX.
     * @param object|null   $log      OpenCart Log for caravelpay.log.
     * @param array         $texts    Translated connector texts (language file keys "caravel_<key>").
     * @param Api|null      $api      API (tests).
     * @param callable|null $clock    Clock (tests).
     * @param Store|null    $store    Tables (tests).
     */
    public function __construct($db, $prefix, $log, array $texts = array(), ?Api $api = null, $clock = null, ?Store $store = null)
    {
        $this->store = $store ?: new Store($db, $prefix);
        $api = $api ?: new SdkApi(array('api_base' => Urls::configuredApiBase(), 'user_agent' => 'CaravelPay-OpenCart/' . self::VERSION));
        $this->logger = new Logger($log);
        $this->connection = new Connection(new Settings($this->store), $api, $this->logger, $clock);
        $this->messages = new Messages($texts);
    }

    /**
     * Test mode: may this storefront session see Caravel Pay? Yes for a logged-in administrator when OpenCart shares the
     * admin session with the store (4.1), or for a browser opened through the admin page's tester link (needed on 4.0.2.x,
     * whose admin session cookie is limited to /admin/, so the store never sees the admin's user_id).
     *
     * @param array $session Storefront session data.
     * @param int   $now     Unix time.
     * @return bool
     */
    public static function isTester(array $session, $now)
    {
        return !empty($session['user_id']) || (isset($session['caravelpay_tester']) && (int) $session['caravelpay_tester'] > (int) $now);
    }

    /**
     * A new one-time tester link token (replaces the previous one). Only its hash is stored.
     *
     * @param int $now Unix time.
     * @return string 32 hex characters.
     */
    public function newTesterToken($now)
    {
        $token = bin2hex(random_bytes(16));
        $this->store->setSetting('tester_link', hash('sha256', $token) . '|' . ((int) $now + self::TESTER_LINK_TTL));
        return $token;
    }

    /**
     * Use a tester link token: true once for the current, unexpired token; it is then deleted.
     *
     * @param string $token From the link.
     * @param int    $now   Unix time.
     * @return bool
     */
    public function useTesterToken($token, $now)
    {
        $saved = explode('|', (string) $this->store->getSetting('tester_link'), 2);
        if (count($saved) !== 2 || !preg_match('/^[0-9a-f]{32}$/D', (string) $token) || (int) $saved[1] < (int) $now
            || !hash_equals($saved[0], hash('sha256', (string) $token))) {
            return false;
        }
        $this->store->deleteSetting('tester_link');
        return true;
    }

    /**
     * OpenCart 4.0.2.2 to 4.1.0.3 shows a customer every comment on their order, also the ones added without telling them. The
     * extension's event handler hides its own notes there. Called on install, on the settings page and after a webhook, so an update
     * by file upload gets it too. A failure is logged and never holds up a payment.
     */
    public function keepNotesPrivate()
    {
        try {
            $this->store->addHistoryEvent();
        } catch (\Throwable $error) {
            $this->logger->error('The event that hides notes for the store from customers could not be saved (' . get_class($error) . ').');
        }
    }

    /**
     * What the buyer reads about a payment, in the mail and on their order page.
     *
     * @param object $language OpenCart Language with the extension's catalog texts.
     * @return string
     */
    public static function buyerNote($language)
    {
        $text = trim((string) $language->get('text_payment_confirmed'));
        // OpenCart answers with the key itself when a text is missing.
        return $text === '' || $text === 'text_payment_confirmed' ? 'Payment confirmed.' : $text;
    }

    /**
     * Output that something else printed while the extension was answering (an OpenCart notice shown on screen, another
     * extension's echo). It would break the JSON answer, so it is dropped and noted in caravelpay.log.
     *
     * @param string $where  Which answer.
     * @param string $output What was printed.
     */
    public function discardStrayOutput($where, $output)
    {
        $text = trim(preg_replace('/\s+/', ' ', strip_tags((string) $output)));
        if ('' !== $text) {
            $this->logger->warning('Ignored output printed by another part of the store during ' . $where . ': ' . substr($text, 0, 300));
        }
    }

    /**
     * Connector texts from an OpenCart language array: "caravel_note_paid" -> "note.paid".
     *
     * @param array $language Language data ($this->language->all()).
     * @return array<string,string>
     */
    public static function texts(array $language)
    {
        $texts = array();
        foreach ($language as $key => $value) {
            if (is_string($value) && strpos((string) $key, 'caravel_') === 0) {
                $parts = explode('_', substr($key, 8), 2);
                if (count($parts) === 2) {
                    $texts[$parts[0] . '.' . $parts[1]] = $value;
                }
            }
        }
        return $texts;
    }

    /**
     * @param string $catalogUrl HTTPS catalog URL (HTTP_SERVER / HTTP_CATALOG).
     * @param string $email      Store email.
     * @return ConnectInput
     */
    public static function connectInput($catalogUrl, $email)
    {
        return new ConnectInput($catalogUrl, $email, 'opencart', self::VERSION);
    }

    /**
     * The webhook URL, and the forms checkouts may carry it in (with or without a language argument).
     *
     * @param string $catalogUrl Catalog URL ending in "/".
     * @param string $language   Store language code.
     * @return string[]
     */
    public static function callbackUrls($catalogUrl, $language)
    {
        $base = rtrim((string) $catalogUrl, '/') . '/index.php?route=' . self::ROUTE . '.callback';
        return array($base, $base . '&language=' . rawurlencode((string) $language));
    }

    /**
     * @param Orders $orders       Orders adapter.
     * @param array  $callbackUrls Callback URLs.
     * @return WebhookProcessor
     */
    public function processor(Orders $orders, array $callbackUrls)
    {
        return new WebhookProcessor($this->connection, $orders, $this, $this->messages, $callbackUrls);
    }

    /**
     * @param Orders $orders Orders adapter.
     * @return CheckoutStarter
     */
    public function starter(Orders $orders)
    {
        return new CheckoutStarter($this->connection, $orders, $this->messages);
    }

    public function seen($eventId)
    {
        return $this->store->eventSeen($eventId);
    }

    public function remember($eventId)
    {
        $this->store->rememberEvent($eventId);
    }
}
