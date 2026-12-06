<?php
declare(strict_types=1);

namespace App\Controllers\Shop;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Models\Setting;
use App\Models\User;
use App\Services\AddressService;
use App\Services\CartService;
use App\Services\CheckoutException;
use App\Services\CheckoutService;
use App\Services\Payment\BillplzGateway;
use App\Services\Payment\Payments;
use App\Services\RateLimiter;
use App\Services\ReceiptService;
use App\Services\ShippingRates;
use App\Services\VoucherService;
use App\Services\PaymentSettings;

final class CheckoutController extends Controller
{
    public function show(Request $request): void
    {
        $cart = $this->readyCart();
        $me = Auth::user();
        $member = $me !== null && $me['role'] === 'member' ? $me : null;

        // Prefill: the member's profile + their most recent delivery address.
        $last = $member ? (Database::query('SELECT * FROM orders WHERE user_id = ? ORDER BY id DESC LIMIT 1', [$member['id']])->fetch() ?: []) : [];
        $defaults = [
            'name' => $member['name'] ?? '',
            'email' => $member['email'] ?? '',
            'phone' => $member['phone'] ?? ($last['customer_phone'] ?? ''),
            'line1' => $last['ship_line1'] ?? '',
            'line2' => $last['ship_line2'] ?? '',
            'city' => $last['ship_city'] ?? '',
            'state' => $last['ship_state'] ?? '',
            'postcode' => $last['ship_postcode'] ?? '',
        ];

        // Saved addresses: ?address=ID picks one (ownership-checked), otherwise the default one wins over the last order.
        $saved = $member ? AddressService::forUser((int) $member['id']) : [];
        $picked = null;
        if ($saved !== []) {
            $wanted = (int) $request->input('address', 0);
            foreach ($saved as $a) {
                if ($wanted > 0 ? (int) $a['id'] === $wanted : (int) $a['is_default'] === 1) {
                    $picked = $a;
                }
            }
            if ($picked !== null) {
                $defaults = array_merge($defaults, array_intersect_key($picked, array_flip(AddressService::FIELDS)));
            }
        }

        // A discount code kept from earlier: re-check it against the current cart, and drop it if it no longer applies.
        $voucher = null;
        $discount = 0;
        $voucherNote = null;
        $code = Session::get('voucher');
        if (is_string($code)) {
            $q = VoucherService::quote($code, (int) $cart['subtotal_cents']);
            if ($q['ok']) {
                $voucher = $q['voucher'];
                $discount = $q['discount'];
            } else {
                Session::forget('voucher');
                $voucherNote = $q['message'];
            }
        }

        // Postage for the state already known, with Cash-on-delivery not yet picked; the page updates it as the shopper chooses.
        $ship = $this->shippingFor($cart, (string) ($defaults['state'] ?? ''), '', $discount);

        $loyalty = $this->loyaltyFor($cart, $discount);
        $discount += (int) ($loyalty['cents'] ?? 0);
        $gift = $this->giftFor($cart, $discount);
        $discount += (int) ($gift['cents'] ?? 0);
        $credit = $this->creditFor($cart, $discount);
        $discount += (int) ($credit['cents'] ?? 0);
        $sst = \App\Services\TaxService::forCart($cart['items'], (int) $cart['subtotal_cents'], $discount);

        $this->view('shop/checkout', [
            'title' => 'Checkout',
            'cart' => $cart,
            'voucher' => $voucher,
            'loyalty' => $loyalty,
            'gift' => $gift,
            'credit' => $credit,
            'sst_cents' => $sst,
            'discount_cents' => $discount,
            'voucher_note' => $voucherNote,
            'shipping_error' => $ship['error'],
            'member' => $member,
            'defaults' => $defaults,
            'saved' => $saved,
            'pickedId' => $picked !== null ? (int) $picked['id'] : null,
            'canSave' => $member !== null && count($saved) < AddressService::MAX,
            'states' => config('states'),
            'pickupPoints' => \App\Services\PickupPointService::active(), // empty unless shipping_rules is on
            'methods' => $this->methodsFor($cart),
            'shipping_cents' => $ship['fee'],
            'bank' => PaymentSettings::bank(),
            'scripts' => ['receipt-form.js', 'checkout-shipping.js', 'checkout-remember.js', 'checkout-summary.js'],
            'vendor' => ['select2'],
        ]);
    }

    public function place(Request $request): void
    {
        $cart = $this->readyCart();
        $me = Auth::user();
        $memberId = $me !== null && $me['role'] === 'member' ? (int) $me['id'] : null;

        if (RateLimiter::tooMany('checkout', $request->ip(), 15, 60)) {
            $this->backWithErrors('/checkout', ['form' => 'Too many orders from your network. Please try again later.'], $request->body);
        }
        RateLimiter::hit('checkout', $request->ip());

        $in = [
            'name' => trim($request->str('name')),
            'email' => trim($request->str('email')),
            'phone' => trim($request->str('phone')),
            'line1' => trim($request->str('line1')),
            'line2' => trim($request->str('line2')),
            'city' => trim($request->str('city')),
            'state' => trim($request->str('state')),
            'postcode' => trim($request->str('postcode')),
            'notes' => trim($request->str('notes')),
        ];
        // A logged-in member's order always uses their account email (the field is read-only).
        if ($memberId !== null) {
            $in['email'] = $me['email'];
        }
        // Pickup (shipping rules): no delivery address is needed, but a valid pickup point is.
        $in['fulfilment'] = $request->str('fulfilment') === 'pickup' && \App\Services\Modules::enabled('shipping_rules') ? 'pickup' : 'delivery';
        $in['pickup_point_id'] = $request->str('pickup_point_id');
        $errors = (new Validator($in, ['email' => 'required|email|max:190', 'notes' => 'max:500']))->errors();
        if ($in['fulfilment'] === 'pickup') {
            try {
                \App\Services\PickupPointService::forCheckout((int) $in['pickup_point_id']);
            } catch (CheckoutException $e) {
                $errors['pickup_point_id'] = $e->getMessage();
            }
        } else {
            $errors += AddressService::validate($in);
        }

        $method = $request->str('payment_method');
        // Credit terms are offered only to an approved wholesale account (checked again when the order is placed).
        $creditOk = $method === \App\Services\WholesaleService::METHOD && \App\Services\WholesaleService::offeredNow();
        if (!isset(Payments::checkoutMethods()[$method]) && !$creditOk) {
            $errors['payment_method'] = 'Choose a payment method.';
        }
        // Bank transfer: the receipt, the bank paid from and when. Checked before any order exists.
        $proof = null;
        if ($method === 'bank_transfer') {
            $proof = ReceiptService::prepare($request->body, $_FILES['receipt'] ?? null);
            $errors += $proof['errors'];
            if (!isset($errors['receipt']) && $errors !== []) {
                $errors['receipt'] = 'Please attach your receipt again: for your privacy we cannot keep it between attempts.';
            }
        }

        $newAccount = null;
        if ($memberId === null) {
            if (!Setting::guestCheckoutEnabled()) {
                $this->requireLogin();
            }
            if ($request->str('create_account') === '1') {
                $password = $request->str('password');
                if (strlen($password) < 8 || strlen($password) > 72) {
                    $errors['password'] = 'Password must be 8-72 characters.';
                } elseif ($password !== $request->str('password_confirmation')) {
                    $errors['password_confirmation'] = 'Passwords do not match.';
                } elseif (!isset($errors['email']) && User::findByEmail($in['email']) !== null) {
                    $errors['email'] = 'That email already has an account. Please log in to check out.';
                }
                $newAccount = ['password' => $password];
            }
        }

        if ($errors !== []) {
            $this->backWithErrors('/checkout', $errors, $request->body);
        }

        $voucherCode = Session::get('voucher');
        $pointsWanted = $memberId !== null ? (int) Session::get('points', 0) : 0;
        $giftCode = Session::get('gift_card');
        $useCredit = $memberId !== null && Session::get('use_credit') === true;
        try {
            $result = CheckoutService::place((int) CartService::id(), $in, $method, $memberId, $newAccount, is_string($_COOKIE['ref'] ?? null) ? $_COOKIE['ref'] : null, is_string($voucherCode) ? $voucherCode : null, $pointsWanted, is_string($giftCode) ? $giftCode : null, $useCredit);
        } catch (CheckoutException $e) {
            $toCart = in_array($e->getMessage(), ['Your cart is empty.', \App\Services\CartService::EXPIRED_MESSAGE], true);
            $this->backWithErrors($toCart ? '/cart' : '/checkout', ['form' => $e->getMessage()], $request->body);
        }
        Session::forget('voucher');
        Session::forget('points');
        Session::forget('gift_card');
        Session::forget('use_credit');

        // Optional newsletter sign-up at checkout: a confirmation email is sent, the address is added only once confirmed.
        if ($request->str('newsletter') === '1' && \App\Services\Modules::enabled('newsletter')) {
            \App\Services\NewsletterService::subscribe((string) ($in['email'] ?? ''));
        }

        if ($newAccount !== null) {
            Auth::login(User::find($result['user_id']));
        }
        if ($memberId !== null && $request->str('save_address') === '1') {
            AddressService::saveFromOrder($memberId, $in);
        }
        $orderPage = $result['user_id'] !== null
            ? '/member/orders/' . $result['order_no']
            : '/order/' . $result['order_no'] . '/' . $result['token'];
        if ($method === 'billplz') {
            $pay = BillplzGateway::start((int) $result['order_id']);
            if (isset($pay['url'])) {
                redirect($pay['url']);
            }
            Session::flash('success', 'Your order has been placed, but the payment could not be started: ' . $pay['error'] . ' Use "Pay now" below to try again.');
            redirect($orderPage);
        }
        $thanks = 'Thank you! Your order has been placed.';
        if ($proof !== null && $proof['clean'] !== null) {
            try {
                ReceiptService::commit((int) $result['order_id'], $proof['clean'], $proof['info'], $_FILES['receipt'], $result['user_id'] !== null ? (int) $result['user_id'] : null);
                $thanks .= ' We have your payment receipt and will check it shortly.';
            } catch (\Throwable $e) {
                error_log('Receipt not saved for order ' . $result['order_no'] . ': ' . $e->getMessage());
                $thanks = 'Your order has been placed, but we could not save your receipt. Please upload it again below.';
            }
        }
        Session::flash('success', $thanks);
        redirect($orderPage);
    }

    /** Cart must exist, be non-empty and have no unavailable lines; guests need guest checkout on. */
    /** Apply a discount code to this checkout. Rate limited per network, so codes cannot be guessed in bulk. */
    public function applyVoucher(Request $request): void
    {
        if (RateLimiter::tooMany('voucher', $request->ip(), 20, 10)) {
            $this->backWithErrors('/checkout', ['voucher' => 'Too many codes tried. Please wait a few minutes.']);
        }
        RateLimiter::hit('voucher', $request->ip());

        $code = VoucherService::normalize($request->str('code'));
        if ($code === '') {
            $this->backWithErrors('/checkout', ['voucher' => 'Enter a code.']);
        }
        $cart = CartService::summary();
        $q = VoucherService::quote($code, (int) $cart['subtotal_cents']);
        if (!$q['ok']) {
            $this->backWithErrors('/checkout', ['voucher' => $q['message']]);
        }
        Session::set('voucher', $code);
        $this->success('/checkout', 'Code applied. You save RM' . number_format($q['discount'] / 100, 2) . '.');
    }

    public function removeVoucher(Request $request): void
    {
        Session::forget('voucher');
        $this->success('/checkout', 'Code removed.');
    }

    /**
     * The postage the checkout page shows, from the cart's own data: never a figure sent by the browser.
     * @return array{ok:bool, error:?string, fee:int, cod:int, zone:?string, kg:?int, actual_kg:?string}
     */
    private function shippingFor(array $cart, string $state, string $method, int $discount, bool $pickup = false): array
    {
        $lines = array_map(fn($i) => ['weight_kg' => $i['weight_kg'], 'qty' => (int) $i['qty'], 'digital' => $i['digital']], $cart['items']);
        try {
            $q = ShippingRates::quote($lines, (int) $cart['subtotal_cents'] - $discount, $state, $method, $pickup);
            return ['ok' => true, 'error' => null, 'fee' => $q['fee'], 'cod' => $q['cod'], 'zone' => $q['zone'], 'kg' => $q['kg'], 'actual_kg' => $q['actual_kg']];
        } catch (CheckoutException $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'fee' => 0, 'cod' => 0, 'zone' => null, 'kg' => null, 'actual_kg' => null];
        }
    }

    /** Cash on delivery needs a courier to collect cash, so it is not offered for a cart with a digital product. */
    private function methodsFor(array $cart): array
    {
        $methods = Payments::checkoutMethods();
        $hasDigital = array_filter($cart['items'], fn($i) => $i['digital']) !== [];
        if ($hasDigital) {
            unset($methods['cod']);
        }
        if (\App\Services\WholesaleService::offeredNow()) {
            $methods[\App\Services\WholesaleService::METHOD] = new \App\Services\Payment\CreditTerms();
        }
        return $methods;
    }

    /** The voucher discount plus any loyalty points in this checkout, re-checked against the cart. */
    private function discountFor(array $cart): int
    {
        $voucher = 0;
        $code = Session::get('voucher');
        if (is_string($code)) {
            $q = VoucherService::quote($code, (int) $cart['subtotal_cents']);
            $voucher = $q['ok'] ? (int) $q['discount'] : 0;
        }
        $loyalty = $this->loyaltyFor($cart, $voucher);
        $afterLoyalty = $voucher + (int) ($loyalty['cents'] ?? 0);
        $gift = $this->giftFor($cart, $afterLoyalty);
        $afterGift = $afterLoyalty + (int) ($gift['cents'] ?? 0);
        $credit = $this->creditFor($cart, $afterGift);
        return $afterGift + (int) ($credit['cents'] ?? 0);
    }

    /**
     * Store credit for a signed-in member: the balance, and how much would be used now (only when they chose to use it).
     * @return array{balance:float, cents:int}|null
     */
    private function creditFor(array $cart, int $discountCents): ?array
    {
        $me = Auth::user();
        if ($me === null || $me['role'] !== 'member' || !\App\Services\Modules::enabled('store_credit')) {
            return null;
        }
        $balance = \App\Services\StoreCreditService::balance((int) $me['id']);
        $cents = Session::get('use_credit') === true
            ? \App\Services\StoreCreditService::reserve((int) $me['id'], max(0, (int) $cart['subtotal_cents'] - $discountCents))
            : 0;
        return ['balance' => $balance, 'cents' => $cents];
    }

    public function useCredit(Request $request): void
    {
        $me = Auth::user();
        if ($me === null || $me['role'] !== 'member') {
            $this->backWithErrors('/checkout', ['credit' => 'Log in to use your store credit.']);
        }
        Session::set('use_credit', true);
        $this->success('/checkout', 'Store credit will be used on this order. Your total is updated below.');
    }

    public function removeCredit(Request $request): void
    {
        Session::forget('use_credit');
        $this->success('/checkout', 'Store credit removed from this order.');
    }

    /**
     * The gift card in this checkout: what it covers now and its balance. Null when no code is entered or the module is off.
     * @return array{ok:bool, message:string, cents:int, balance:int}|null
     */
    private function giftFor(array $cart, int $discountCents): ?array
    {
        $code = Session::get('gift_card');
        if (!is_string($code) || !\App\Services\Modules::enabled('gift_cards')) {
            return null;
        }
        $q = \App\Services\GiftCardService::quote($code, max(0, (int) $cart['subtotal_cents'] - $discountCents));
        if (!$q['ok']) {
            Session::forget('gift_card');
            return null;
        }
        return $q;
    }

    /** Apply a gift card code on this checkout. Rate limited against guessing. */
    public function useGiftCard(Request $request): void
    {
        if (RateLimiter::tooMany('gift_card', $request->ip(), 10, 15)) {
            $this->backWithErrors('/checkout', ['gift' => 'Too many attempts. Please wait a few minutes.']);
        }
        RateLimiter::hit('gift_card', $request->ip());
        $code = \App\Services\GiftCardService::normalise($request->str('code'));
        $cart = CartService::summary();
        $q = \App\Services\GiftCardService::quote($code, (int) $cart['subtotal_cents']);
        if (!$q['ok']) {
            $this->backWithErrors('/checkout', ['gift' => $q['message']]);
        }
        Session::set('gift_card', implode('-', str_split($code, 4)));
        $this->success('/checkout', 'Gift card applied. Your total is updated below.');
    }

    public function removeGiftCard(Request $request): void
    {
        Session::forget('gift_card');
        $this->success('/checkout', 'Gift card removed.');
    }

    /**
     * What the points box shows: the balance, the points that would be used now, and their value.
     * Null for guests and while the loyalty module is off.
     * @return array{balance:int, applied:int, cents:int}|null
     */
    private function loyaltyFor(array $cart, int $voucherCents): ?array
    {
        $me = Auth::user();
        if ($me === null || $me['role'] !== 'member' || !\App\Services\Modules::enabled('loyalty')) {
            return null;
        }
        $items = max(0, (int) $cart['subtotal_cents'] - $voucherCents);
        $requested = (int) Session::get('points', 0);
        $balance = \App\Services\LoyaltyService::balance((int) $me['id']);
        $lp = \App\Services\LoyaltyService::discountFor((int) $me['id'], $items, $requested);
        return ['balance' => $balance, 'applied' => $lp['points'], 'cents' => $lp['cents']];
    }

    /** Use points on this checkout (member only). Saved in the session like a discount code. */
    public function usePoints(Request $request): void
    {
        $me = Auth::user();
        if ($me === null || $me['role'] !== 'member') {
            $this->backWithErrors('/checkout', ['points' => 'Log in to use your points.']);
        }
        $raw = trim($request->str('points'));
        if (!ctype_digit($raw) || (int) $raw < 1) {
            $this->backWithErrors('/checkout', ['points' => 'Enter how many points to use.']);
        }
        Session::set('points', min((int) $raw, 1000000));
        $this->success('/checkout', 'Points will be used on this order. Your total is updated below.');
    }

    public function removePoints(Request $request): void
    {
        Session::forget('points');
        $this->success('/checkout', 'Points removed from this order.');
    }

    /** Postage for the state and payment method the shopper has picked, so the page can show it as they choose. */
    public function shippingQuote(Request $request): void
    {
        header('Cache-Control: no-store');
        $cart = CartService::summary();
        if ($cart['items'] === []) {
            Response::json(['ok' => false, 'error' => 'Your cart is empty.', 'shipping' => money(0), 'total' => money(0)]);
        }
        $discount = $this->discountFor($cart);
        $state = $request->str('state');
        // Pickup: postage is nil, and the zone (for the COD rate) comes from the chosen point.
        $pickup = $request->str('fulfilment') === 'pickup' && \App\Services\Modules::enabled('shipping_rules');
        if ($pickup) {
            try {
                $state = (string) \App\Services\PickupPointService::forCheckout((int) $request->str('pickup_point_id'))['state'];
            } catch (CheckoutException $e) {
                Response::json(['ok' => false, 'error' => $e->getMessage(), 'shipping' => money(0), 'total' => money(((int) $cart['subtotal_cents'] - $discount) / 100)]);
            }
        }
        $ship = $this->shippingFor($cart, $state, $request->str('payment_method'), $discount, $pickup);
        $total = (int) $cart['subtotal_cents'] - $discount + $ship['fee'];
        Response::json([
            'ok' => $ship['ok'],
            'error' => $ship['error'],
            'shipping' => money($ship['fee'] / 100),
            'total' => money($total / 100),
        ]);
    }

    private function readyCart(): array
    {
        $me = Auth::user();
        if (($me === null || $me['role'] !== 'member') && !Setting::guestCheckoutEnabled()) {
            $this->requireLogin();
        }
        $cart = CartService::summary();
        if ($cart['items'] === []) {
            $this->success('/cart', 'Your cart is empty.');
        }
        if ($cart['has_problem']) {
            $this->backWithErrors('/cart', ['form' => 'Some items changed. Please review your cart before checking out.']);
        }
        return $cart;
    }

    private function requireLogin(): never
    {
        Session::set('intended', '/checkout');
        $this->backWithErrors('/login', ['form' => 'Please log in to check out.']);
    }
}
