<?php
namespace Opencart\Catalog\Controller\Extension\Caravelpay\Event;

/**
 * Keeps Caravel Pay's notes for the store (payout, net amount, "contact the buyer") out of the customer's order page.
 *
 * OpenCart 4.0.2.0, 4.0.2.1 and 4.1.0.4 leave out comments that were added without telling the customer; 4.0.2.2 to 4.1.0.3 show
 * them. This runs after model/account/order getHistories(), which only the customer's account uses, and does the same for this
 * extension's own notes. Comments written by the store or by other extensions are left as they are. The admin sees everything.
 */
class History extends \Opencart\System\Engine\Controller
{
    /**
     * @param string $route  The model method.
     * @param array  $args   Its arguments.
     * @param mixed  $output Its answer: rows with comment and notify.
     */
    public function index(string &$route = '', array &$args = [], mixed &$output = null): void
    {
        if (!is_array($output)) {
            return;
        }
        foreach ($output as $key => $row) {
            if (isset($row['comment'], $row['notify']) && !$row['notify'] && str_contains((string) $row['comment'], 'Caravel Pay')) {
                $output[$key]['comment'] = '';
            }
        }
    }
}
