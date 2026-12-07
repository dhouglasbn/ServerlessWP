<?php

namespace FluentForm\App\Modules\Payments\PaymentMethods\Stripe;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

use FluentForm\App\Helpers\Helper;
use FluentForm\App\Models\Submission;
use FluentForm\App\Models\Transaction;
use FluentForm\App\Services\FormBuilder\ShortCodeParser;
use FluentForm\Framework\Helpers\ArrayHelper;
use FluentForm\App\Modules\Payments\PaymentHelper;
use FluentForm\App\Modules\Payments\PaymentMethods\BaseProcessor;
use FluentForm\App\Modules\Payments\PaymentMethods\Stripe\API\CheckoutSession;
use FluentForm\App\Modules\Payments\PaymentMethods\Stripe\API\ApiRequest;
use FluentForm\App\Modules\Payments\PaymentMethods\Stripe\API\Plan;
use FluentForm\App\Services\Form\SubmissionHandlerService;

class StripeProcessor extends BaseProcessor
{
    public $method = 'stripe';

    protected $form;

    public function init()
    {
        add_action('fluentform/process_payment_stripe_hosted', array($this, 'handlePaymentAction'), 10, 6);
        add_action('fluentform/payment_frameless_' . $this->method, array($this, 'handleSessionRedirectBack'));
    }

    public function handlePaymentAction($submissionId, $submissionData, $form, $methodSettings, $hasSubscriptions, $totalPayable)
    {
        $this->setSubmissionId($submissionId);
        $this->form = $form;
        $submission = $this->getSubmission();
        $paymentTotal = $this->getAmountTotal();

        if (!$paymentTotal && !$hasSubscriptions) {
            return false;
        }

        // Create the initial transaction here
        $transaction = $this->createInitialPendingTransaction($submission, $hasSubscriptions);

        $this->handleCheckoutSession($transaction, $submission, $form, $methodSettings);
    }

    public function handleCheckoutSession($transaction, $submission, $form, $methodSettings)
    {

        $formSettings = PaymentHelper::getFormSettings($form->id);

        $args = [
            'fluentform_payment' => $submission->id,
            'payment_method'     => $this->method,
            'transaction_hash'   => $transaction->transaction_hash,
            'type'               => 'success'
        ];


        $successUrl = add_query_arg($args, site_url('index.php'));

        $cancelUrl = $submission->source_url;

        if (!wp_http_validate_url($cancelUrl)) {
            $cancelUrl = site_url($cancelUrl);
        }
        

        $checkoutArgs = [
            'cancel_url'                 => wp_sanitize_redirect($cancelUrl),
            'success_url'                => wp_sanitize_redirect($successUrl),
            'locale'                     => 'auto',
            'billing_address_collection' => 'auto',
            'client_reference_id'        => $submission->id,
            'customer_email'             => $transaction->payer_email,
            'metadata'                   => [
                'submission_id'  => $submission->id,
                'form_id'        => $form->id,
                'transaction_id' => ($transaction) ? $transaction->id : ''
            ]
        ];

        if (ArrayHelper::get($methodSettings, 'settings.require_billing_info.value') == 'yes') {
            $checkoutArgs['billing_address_collection'] = 'required';
        }

        if (ArrayHelper::get($methodSettings, 'settings.require_shipping_info.value') == 'yes') {
            $checkoutArgs['shipping_address_collection'] = [
                'allowed_countries' => StripeSettings::supportedShippingCountries()
            ];
        }

        if ($lineItems = $this->getFormattedItems($submission->currency)) {
            $checkoutArgs['line_items'] = $lineItems;
        }

        $receiptEmail = PaymentHelper::getCustomerEmail($submission, $form);

        if ($receiptEmail) {
            $checkoutArgs['customer_email'] = $receiptEmail;
        }

        if ($transaction->transaction_type == 'subscription') {
            unset($checkoutArgs['submit_type']);

            $subscriptions = $this->getSubscriptions();
            $subscription = $subscriptions[0];

            if ($subscription->initial_amount) {
                if (!isset($checkoutArgs['line_items'])) {
                    $checkoutArgs['line_items'] = [];
                }
                $price = $subscription->initial_amount;
                if (PaymentHelper::isZeroDecimal($transaction->currency)) {
                    $price = intval($price / 100);
                }
                $checkoutArgs['line_items'][] = [
                    'amount'   => $price,
                    'currency' => $transaction->currency,
                    /* translators: %s is the plan name */
                    'name'     => sprintf(__('Signup fee for %s', 'fluentform'), $subscription->plan_name),
                    'quantity' => 1
                ];
            }

            $stripePlan = Plan::getSubscriptionPlanBySubscription($subscription, $transaction->currency);

            if(is_wp_error($stripePlan)) {
                $this->handlePaymentChargeError($stripePlan->get_error_message(), $submission, $transaction);
            }

            $this->updateSubscription($subscription->id, [
                'vendor_plan_id' => $stripePlan->id
            ]);

            $subsArgs = [
                'items' => [
                    [
                        'plan'     => $stripePlan->id,
                        'quantity' => $subscription->quantity ? $subscription->quantity : 1
                    ]
                ]
            ];

            if ($subscription->trial_days) {
                $subsArgs['trial_period_days'] = $subscription->trial_days;
            }

            $subsArgs['metadata'] = $this->getIntentMetaData($submission, $form, $transaction);

            $checkoutArgs['subscription_data'] = $subsArgs;

        } else {
            $checkoutArgs['submit_type'] = 'auto';
            $checkoutArgs['payment_intent_data'] = $this->getPaymentIntentData($transaction, $submission, $form);
            if ($receiptEmail && ArrayHelper::get($formSettings, 'disable_stripe_payment_receipt') != 'yes') {
                $checkoutArgs['payment_intent_data']['receipt_email'] = $receiptEmail;
            }
        }
        if ($formSettings['transaction_type'] == 'donation' && $transaction->transaction_type != 'subscription') {
            $checkoutArgs['submit_type'] = 'donate';
        }

        $checkoutArgs = apply_filters_deprecated(
            'fluentform_stripe_checkout_args',
            [
                $checkoutArgs,
                $submission,
                $transaction,
                $form
            ],
            FLUENTFORM_FRAMEWORK_UPGRADE,
            'fluentform/stripe_checkout_args',
            'Use fluentform/stripe_checkout_args instead of fluentform_stripe_checkout_args.'
        );

        $checkoutArgs = apply_filters('fluentform/stripe_checkout_args', $checkoutArgs, $submission, $transaction, $form);

        // If FluentForm Pro is not installed, apply the fee 1.9%
        if (!Helper::hasPro()) {
            if ($transaction->transaction_type == 'subscription') {
                $checkoutArgs['subscription_data']['application_fee_percent'] = 1.9; // 1.9%
            } else {
                // Total amount of 1.9%
                $applicationFeeAmount = $this->calculateApplicationFeeAmount(
                    $transaction->payment_total,
                    $transaction->currency
                );
                $checkoutArgs['payment_intent_data']['application_fee_amount'] = $applicationFeeAmount;
            }
        }

        $session = CheckoutSession::create($checkoutArgs);

        if (!empty($session->error) || is_wp_error($session)) {
            $error = __('Something is wrong', 'fluentform');
            if (is_wp_error($session)) {
                $error = $session->get_error_message();
            } else if (!empty($session->error->message)) {
                $error = $session->error->message;
            }
            $errorMessage = __('Stripe Error: ', 'fluentform') . $error;
            wp_send_json([
                'errors' => apply_filters('fluentform/payment_error_message', $errorMessage, $submission, $this->form)
            ], 423);
        }

        $this->setMetaData('stripe_session_id', $session->id);

        $logData = [
            'parent_source_id' => $submission->form_id,
            'source_type'      => 'submission_item',
            'source_id'        => $submission->id,
            'component'        => 'Payment',
            'status'           => 'info',
            'title'            => __('Redirect to Stripe', 'fluentform'),
            'description'      => __('User redirect to Stripe for completing the payment', 'fluentform')
        ];
        do_action('fluentform/log_data', $logData);

        $responseData = SubmissionHandlerService::flagSkipSuccessEvent([
            'nextAction' => 'payment',
            'actionName' => 'stripeRedirectToCheckout',
            'sessionId'  => $session->id,
            'message'    => __('You are redirecting to stripe.com to complete the purchase. Please wait while you are redirecting....', 'fluentform'),
            'result'     => [
                'insert_id' => $submission->id
            ]
        ], 'spam' === $submission->status, $form);

        wp_send_json_success($responseData, 200);
    }

    protected function calculateApplicationFeeAmount($paymentTotal, $currency)
    {
        if (PaymentHelper::isZeroDecimal($currency)) {
            $paymentTotal = intval($paymentTotal / 100);
        }

        return (int) ($paymentTotal * 0.019);
    }

    protected function getPaymentIntentData($transaction, $submission, $form)
    {
        $data = [
            'capture_method'              => 'automatic',
            'description'                 => $form->title,
            'statement_descriptor_suffix' => StripeSettings::getPaymentDescriptor($form),
        ];

        $paymentSettings = PaymentHelper::getFormSettings($form->id, 'admin');
        $intentMeta = $this->getIntentMetaData($submission, $form, $transaction, $paymentSettings);

        $data['metadata'] = $intentMeta;
        return $data;
    }

    public function getFormattedItems($currency)
    {
        $orderItems = $this->getOrderItems();

        $discountItems = $this->getDiscountItems();

        $discountTotal = 0;
        foreach ($discountItems as $item) {
            $discountTotal += $item->line_total;
        }

        $orderTotal = 0;
        foreach ($orderItems as $orderItem) {
            $orderTotal += $orderItem->line_total;
        }

        $formattedItems = [];
        $discountDistributed = 0;
        $itemCount = count($orderItems);

        foreach ($orderItems as $index => $item) {
            $price = $item->item_price;
            $quantity = $item->quantity ?: 1;

            if ($discountTotal && $orderTotal) {
                if ($index === $itemCount - 1) {
                    // Last item absorbs any remaining discount not yet distributed.
                    // intval floors the per-unit price, so (unitPrice * quantity) may be
                    // less than lineTotal. The difference (remainder) is 0..quantity-1 cents.
                    // When remainder > 0 we split into two Stripe line items:
                    //   (quantity - remainder) units at the floor price, and
                    //   remainder units at floor + 1 cent,
                    // so the total adds up exactly. e.g. $28.00 / 3 → 2×$9.33 + 1×$9.34 = $28.00
                    $remainingDiscount = $discountTotal - $discountDistributed;
                    $lineTotal = ($price * $quantity) - $remainingDiscount;
                    $unitPrice = intval($lineTotal / $quantity);
                    $remainder = $lineTotal - ($unitPrice * $quantity);

                    if ($remainder > 0 && $quantity > 1) {
                        $basePrice = $unitPrice;
                        $extraPrice = $unitPrice + 1;

                        if (PaymentHelper::isZeroDecimal($currency)) {
                            $basePrice = intval($basePrice / 100);
                            $extraPrice = intval($extraPrice / 100);
                        }

                        $formattedItems[] = [
                            'amount'   => $basePrice,
                            'currency' => $currency,
                            'name'     => $item->item_name,
                            'quantity' => $quantity - $remainder
                        ];
                        $formattedItems[] = [
                            'amount'   => $extraPrice,
                            'currency' => $currency,
                            'name'     => $item->item_name,
                            'quantity' => $remainder
                        ];
                        continue;
                    }

                    $price = $unitPrice;
                } else {
                    $itemDiscount = (int) round(($discountTotal / $orderTotal) * $price);
                    $discountDistributed += $itemDiscount * $quantity;
                    $price = $price - $itemDiscount;
                }
            }

            if (PaymentHelper::isZeroDecimal($currency)) {
                $price = intval($price / 100);
            }

            $stripeLine = [
                'amount'   => $price,
                'currency' => $currency,
                'name'     => $item->item_name,
                'quantity' => $quantity
            ];

            $formattedItems[] = $stripeLine;
        }

        return $formattedItems;
    }

    public function handleSessionRedirectBack($data)
    {
        $type = sanitize_text_field($data['type']);
        $submissionId = intval($data['fluentform_payment']);
        $this->setSubmissionId($submissionId);

        $submission = $this->getSubmission();

        if (!$submission) {
            return;
        }

        if ($type == 'success') {
            if ($this->getMetaData('is_form_action_fired') == 'yes') {
                $returnData = $this->getReturnData();
            } else {
                $sessionId = $this->getMetaData('stripe_session_id');
                $session = CheckoutSession::retrieve($sessionId, [
                    'expand' => [
                        'subscription.latest_invoice.payment_intent',
                        'payment_intent'
                    ]
                ], $submission->form_id);

                if ($session && !is_wp_error($session) && $session->customer) {
                    $transactionHash = sanitize_text_field($data['transaction_hash']);
                    $transaction = $this->getTransaction($transactionHash, 'transaction_hash');
                    $returnData = $this->processStripeSession($session, $submission, $transaction);
                } else {
                    $error = __('Sorry! No Valid payment session found. Please try again','fluentform');
                    if (is_wp_error($session)) {
                        $error = $session->get_error_message();
                    }
                    $returnData = [
                        'insert_id' => $submission->id,
                        'title'     => __('Failed to retrieve session data', 'fluentform'),
                        'result'    => false,
                        'error'     => $error
                    ];
                }
            }
        } else {
            $returnData = [
                'insert_id' => $submission->id,
                'result'    => false,
                'error'     => apply_filters('fluentform/stripe_payment_cancelled_message', __('Looks like you have cancelled the payment. Please try again!', 'fluentform'), $submission, $this->form)
            ];
        }

        $returnData['type'] = $type;

        if (!isset($returnData['is_new'])) {
            $returnData['is_new'] = false;
        }

        $this->showPaymentView($returnData);
    }

    public function processStripeSession($session, $submission, $transaction)
    {
        global $wpdb;
        $lock = 'ff_stripe_' . md5($wpdb->prefix . 'submission|' . $submission->id);
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== 1) {
            return $this->pendingPaymentData($submission) + ['stripe_settlement_retry' => true];
        }
        try {
            $currentSubmission = Submission::find($submission->id);
            $currentTransaction = Transaction::find($transaction->id);
            if (!$currentSubmission || !$currentTransaction) {
                return $this->pendingPaymentData($submission);
            }
            $this->submission = null;
            return $this->processLockedStripeSession($session, $currentSubmission, $currentTransaction);
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    private function processLockedStripeSession($session, $submission, $transaction)
    {
        $this->setSubmissionId($submission->id);

        if ($transaction->status == 'paid' && $submission->payment_status == 'paid') {
            if ('unconfirmed' === ($submission->status ?? '') && $this->getMetaData('_double_optin_hash')) {
                return $this->settledDisplayData($submission);
            }
            return $this->getReturnData();
        }

        if (PaymentHelper::isReversedPaymentStatus($submission->payment_status)) {
            return $this->reversedDisplayData($submission);
        }

        $invoice = empty($session->subscription->latest_invoice) ? $session : $session->subscription->latest_invoice;

        $manual = 'onetime' === $transaction->transaction_type
            && ('requires_capture' === $transaction->status || self::usesManualCapture($invoice->payment_intent ?? null));
        if ($manual && 'requires_capture' === ($invoice->payment_intent->status ?? '')) {
            ApiRequest::set_secret_key(StripeSettings::getSecretKey($submission->form_id));
            $intent = ApiRequest::request([], 'payment_intents/' . $invoice->payment_intent->id, 'GET');
            if (!$intent || is_wp_error($intent) || $intent->id !== $invoice->payment_intent->id
                || strtolower($intent->currency) !== strtolower($transaction->currency)) {
                return $this->settlementRetryData($submission);
            }
            $invoice->payment_intent = $intent;
        }

        // was: intent only; a $0 invoice has none, so the invoice decides
        $paymentStatus = $this->getIntentSuccessName($invoice->payment_intent, $invoice);

        if (!$paymentStatus) {
            // Intent did not succeed (declined / requires_action / processing / etc.):
            // do NOT run success processing (status->paid, subscription activation,
            // fulfillment, action firing). Leave the status as-is so a later webhook can
            // still settle it, and return display data only.
            return $this->pendingPaymentData($submission);
        }

        if ($manual && 'paid' === $paymentStatus) {
            return $this->settleManualSession($invoice, $submission, $transaction);
        }

        // was: an unconditional write; a refund recorded after the check above was overwritten with paid
        if (!$this->changeSubmissionPaymentStatusUnlessReversed($paymentStatus)) {
            return $this->reversedDisplayData($submission);
        }

        if($transaction->transaction_type == 'subscription') {
            $subscriptions = $this->getSubscriptions();

            if($subscriptions) {
                $this->processSubscriptionSuccess($subscriptions, $invoice, $submission);

                $vendorSubscription = $session->subscription;
                if($vendorSubscription) {
                    Plan::maybeSetCancelAt($subscriptions[0], $vendorSubscription);
                }
            }
        }

        if (!$this->processOneTimeSuccess($invoice, $transaction, $paymentStatus)) {
            return $this->reversedDisplayData($submission);
        }

        if ('requires_capture' === $paymentStatus && 'onetime' === $transaction->transaction_type) {
            $this->recalculatePaidTotal();
            return $this->pendingPaymentData($submission);
        }

        $returnData = $this->completePaymentSubmission(false);
        $this->recalculatePaidTotal();
        $returnData['is_new'] = $this->getMetaData('is_form_action_fired') === 'yes';

        return $returnData;
    }

    private function settleManualSession($invoice, $submission, $transaction)
    {
        $committed = false;
        $settled = false;
        $previousMarker = $this->getMetaData('is_form_action_fired');
        try {
            wpFluent()->transaction(function () use ($invoice, &$submission, &$transaction, &$settled) {
                $currentSubmission = Submission::lockForUpdate()->find($submission->id);
                $currentTransaction = Transaction::lockForUpdate()->find($transaction->id);
                if (!$currentSubmission || !$currentTransaction
                    || !in_array($currentSubmission->payment_status, ['pending', 'requires_capture'], true)
                    || !in_array($currentTransaction->status, ['pending', 'requires_capture'], true)) {
                    return;
                }
                $submission = $currentSubmission;
                $transaction = $currentTransaction;
                $this->submission = null;
                if (!$this->changeSubmissionPaymentStatusUnlessReversed('paid')
                    || !$this->processOneTimeSuccess($invoice, $transaction, 'paid')) {
                    throw new \RuntimeException('Payment settlement temporarily unavailable');
                }
                $this->recalculatePaidTotal();
                $settled = true;
            });
            if (!$settled) {
                $this->submission = null;
                $current = Submission::find($submission->id);
                if ($current && 'paid' === $current->payment_status) {
                    return $this->settledDisplayData($current);
                }
                return $this->pendingPaymentData($submission);
            }
            $committed = true;
            // Supported form consumers (e.g. Double Opt-in) may send a response and exit here.
            // Their state and the financial settlement must already be committed.
            $currentSubmission = $this->getSubmission();
            if ('unconfirmed' === ($currentSubmission->status ?? '') && $this->getMetaData('_double_optin_hash')) {
                return $this->settledDisplayData($currentSubmission);
            }
            $result = $this->completePaymentSubmission(false);
            if (is_wp_error($result) || !empty($result['error'])) {
                throw new \RuntimeException('Payment settlement temporarily unavailable');
            }
            return $result;
        } catch (\Throwable $error) {
            // Completed actions remain authoritative when later confirmation rendering fails.
            if ($committed && 'yes' !== $previousMarker && 'yes' !== $this->getMetaData('is_form_action_fired')) {
                wpFluent()->transaction(function () use ($submission, $transaction, $previousMarker) {
                    $currentSubmission = Submission::lockForUpdate()->find($submission->id);
                    $currentTransaction = Transaction::lockForUpdate()->find($transaction->id);
                    if (!$currentSubmission || !$currentTransaction || 'paid' !== $currentSubmission->payment_status
                        || 'paid' !== $currentTransaction->status) {
                        return;
                    }
                    $this->changeSubmissionPaymentStatusUnlessReversed('requires_capture');
                    $this->changeTransactionStatusUnlessReversed($transaction->id, 'requires_capture');
                    $this->updateTransaction($transaction->id, [
                        'payment_total' => $transaction->payment_total,
                        'charge_id' => $transaction->charge_id,
                        'payment_note' => $transaction->payment_note ?? null,
                    ]);
                    if ('yes' !== $previousMarker) {
                        $this->deleteMetaData('is_form_action_fired');
                    }
                    $this->recalculatePaidTotal();
                });
            }
            $this->submission = null;
            return $this->settlementRetryData($submission);
        }
    }

    private function settlementRetryData($submission)
    {
        return $this->pendingPaymentData($submission) + ['stripe_settlement_retry' => true];
    }

    private function settledDisplayData($submission)
    {
        $formData = $submission->response;
        if (is_string($formData)) {
            $formData = json_decode($formData, true);
        }
        return [
            'insert_id' => $submission->id,
            'result' => (new SubmissionHandlerService())->getReturnData($submission->id, $this->getForm(), is_array($formData) ? $formData : []),
            'error' => '',
        ];
    }

    private function pendingPaymentData($submission)
    {
        return [
            'insert_id' => $submission->id,
            'result'    => false,
            'title'     => __('Payment Pending', 'fluentform'),
            'error'     => __('Your payment is being processed and hasn\'t been confirmed yet. You\'ll receive a confirmation once it completes.', 'fluentform'),
        ];
    }

    /**
     * Stripe issues no PaymentIntent for an invoice that owes nothing -- a trial, or a
     * first invoice discounted to zero. Such an invoice is already settled, so the
     * absence of an intent must not be read as an unsettled payment.
     *
     * All three conditions are required: a declined or in-flight intent is a non-null
     * object, so it can never reach here, and a nonzero or unpaid invoice is still denied.
     */
    protected function isSettledZeroInvoice($invoice)
    {
        return empty($invoice->payment_intent)
            && isset($invoice->status, $invoice->amount_due)
            && 'paid' === $invoice->status
            && 0 === (int) $invoice->amount_due;
    }

    protected function getIntentSuccessName($intent, $invoice = null)
    {
        if (!$intent || !$intent->status) {
            // was: false, which the callers then stored as the string '0' for a settled $0 invoice
            return $this->isSettledZeroInvoice($invoice) ? 'paid' : false;
        }

        $successStatuses = [
            'succeeded'        => 'paid',
            'requires_capture' => 'requires_capture'
        ];

        if (isset($successStatuses[$intent->status])) {
            return $successStatuses[$intent->status];
        }

        return false;
    }

    public static function usesManualCapture($intent, $charge = null)
    {
        // Stripe allows the selected method to override the intent-wide capture mode.
        $charge = $charge ?? $intent->charges->data[0] ?? $intent->latest_charge ?? null;
        $type = $charge->payment_method_details->type ?? $intent->payment_method->type ?? null;
        $captureMethod = $type ? ($intent->payment_method_options->{$type}->capture_method ?? null) : null;
        return 'manual' === ($captureMethod ?? $intent->capture_method ?? null);
    }

    protected function getDescriptor($title)
    {
        $illegal = array('<', '>', '"', "'");
        // Remove slashes
        $descriptor = stripslashes($title);
        // Remove illegal characters
        $descriptor = str_replace($illegal, '', $descriptor);
        // Trim to 22 characters max
        return substr($descriptor, 0, 22);
    }

    protected function formatAddress($address)
    {
        $addressArray = [
            'line1'       => $address->line1,
            'line2'       => $address->line2,
            'city'        => $address->city,
            'state'       => $address->state,
            'postal_code' => $address->postal_code,
            'country'     => $address->country,
        ];
        return implode(', ', array_filter($addressArray));
    }

    public function handleRefund($event)
    {
        $data = $event->data->object;

        $chargeId = $data->payment_intent;
        // Get the Transaction from database
        $transaction = Transaction::where('charge_id', $chargeId)
            ->where('payment_method', 'stripe')
            ->first();

        if (!$transaction) {
            // Not our transaction
            return;
        }

        $submission = Submission::find($transaction->submission_id);

        if (!$submission) {
            return;
        }

        $this->setSubmissionId($submission->id);
        $amountRefunded = $data->amount_refunded;
        if (PaymentHelper::isZeroDecimal($data->currency)) {
            $amountRefunded = $amountRefunded * 100;
        }

        // amount_refunded is cumulative per charge; a subscription's other invoices refund separately.
        $chargeRefunded = (int) Transaction::bySubmission($submission->id)
            ->refunds()
            ->where('charge_id', $chargeId)
            ->sum('payment_total');

        if ($amountRefunded <= $chargeRefunded) {
            return;
        }

        // Remove All Existing Refunds
        Transaction::bySubmission($submission->id)->refunds()->delete();

        $this->refund($amountRefunded, $transaction, $submission, 'stripe', $chargeId, 'Refund from Stripe');

    }

    public function getPaymentMode()
    {
        $stripeSettings = StripeSettings::getSettings();
        return $stripeSettings['payment_mode'];
    }

    // Already reversed (refund/partial-refund/cancel): never resurrect to paid or fire the pipeline.
    // Callers reach here with the latch unset, and getReturnData() would fire it, so display data only.
    protected function reversedDisplayData($submission)
    {
        return [
            'insert_id' => $submission->id,
            'result'    => false,
            'error'     => __('This payment has been reversed.', 'fluentform'),
        ];
    }

    public function processSubscriptionSuccess($subscriptions, $invoice, $submission)
    {
        foreach ($subscriptions as $subscription) {
            $subscriptionStatus = 'active';

            if ($subscription->trial_days) {
                $subscriptionStatus = 'trialling';
            }

            $updateData = [
                'vendor_customer_id' => $invoice->customer,
                'vendor_response'    => maybe_serialize($invoice),
            ];

            if(!$subscription->bill_count && $subscriptionStatus == 'active') {
                $updateData['bill_count'] = 1;
            }

            if (!$subscription->vendor_subscription_id) {
                $updateData['vendor_subscription_id'] = $invoice->subscription;
            }

            $this->updateSubscription($subscription->id, $updateData);
            $subscription = fluentFormApi('submissions')->getSubscription($subscription->id);
            $this->updateSubscriptionStatus($subscription, $subscriptionStatus);
        }

        $logData = [
            'parent_source_id' => $submission->form_id,
            'source_type'      => 'submission_item',
            'source_id'        => $submission->id,
            'component'        => 'Payment',
            'status'           => 'success',
            'title'            => __('Stripe Subscription Charged', 'fluentform'),
            'description'      => __('Stripe recurring subscription successfully initiated', 'fluentform')
        ];

        do_action('fluentform/log_data', $logData);

        if (!empty($invoice->payment_intent->charges->data[0])) {
            $charge = $invoice->payment_intent->charges->data[0];
            $this->recordStripeBillingAddress($charge, $submission);
        }
    }

    protected function recordStripeBillingAddress($charge, $submission)
    {
        if(!is_array($submission->response)) {
            $submission->response = json_decode($submission->response, true);
        }

        if (isset($submission->response['__checkout_billing_address_details'])) {
            return;
        }

        if (empty($charge->billing_details)) {
            return;
        }

        $billingDetails = $charge->billing_details;
        if (!empty($billingDetails->address)) {
            $submission->response['__checkout_billing_address_details'] = $billingDetails->address;
        }
        if (!empty($billingDetails->phone)) {
            $submission->response['__stripe_phone'] = $billingDetails->phone;
        }
        if (!empty($billingDetails->name)) {
            $submission->response['__stripe_name'] = $billingDetails->name;
        }
        if (!empty($billingDetails->email)) {
            $submission->response['__stripe_email'] = $billingDetails->email;
        }

        $this->updateSubmission($submission->id, [
            'response' => json_encode($submission->response)
        ]);

        $logData = [
            'parent_source_id' => $submission->form_id,
            'source_type'      => 'submission_item',
            'source_id'        => $submission->id,
            'component'        => 'Payment',
            'status'           => 'info',
            'title'            => __('Stripe Billing Address Logged', 'fluentform'),
            'description'      => __('Billing address from stripe has been logged in the submission data', 'fluentform')
        ];

        do_action('fluentform/log_data', $logData);
    }

    protected function processOneTimeSuccess($invoice, $transaction, $paymentStatus)
    {
        if ($transaction) {
            // was: also 'status' => 'paid' here, an unconditional write the guarded one below always replaced
            $updateData = [
                'charge_id'    => $invoice->payment_intent ? $invoice->payment_intent->id : null,
                'payment_note' => maybe_serialize($invoice->payment_intent)
            ];

            // was: charge_id null and note null; with no intent the invoice id is the row's only identity
            if ($this->isSettledZeroInvoice($invoice) && !empty($invoice->id)) {
                $updateData['charge_id'] = $invoice->id;
                $updateData['payment_note'] = maybe_serialize($invoice);
                $updateData['payment_total'] = 0;
            } elseif ('onetime' === $transaction->transaction_type
                && ('requires_capture' === $transaction->status || self::usesManualCapture($invoice->payment_intent ?? null))
                && 'paid' === $paymentStatus && isset($invoice->payment_intent->amount_received)) {
                // A captured return can precede the Charge webhook, including a final partial capture.
                $updateData['payment_total'] = (int) $invoice->payment_intent->amount_received;
                if (PaymentHelper::isZeroDecimal($transaction->currency)) {
                    $updateData['payment_total'] *= 100;
                }
            }

            $updateData = array_merge($updateData, $this->retrieveCustomerDetailsFromInvoice($invoice));

            $this->updateTransaction($transaction->id, $updateData);

            return $this->changeTransactionStatusUnlessReversed($transaction->id, $paymentStatus);
        }

        return true;
    }

    protected function getIntentMetaData($submission, $form, $transaction, $paymentSettings = false)
    {
        if (!$paymentSettings) {
            $paymentSettings = PaymentHelper::getFormSettings($form->id, 'admin');
        }

        $intentMeta = [
            'submission_id'  => $submission->id,
            'form_id'        => $form->id,
            'transaction_id' => $transaction->id,
            'wp_plugin'      => 'Fluent Forms Pro',
            'form_title'     => $form->title
        ];
    
        $metaItems = ArrayHelper::get($paymentSettings, 'stripe_meta_data', []);
        if ((ArrayHelper::get($paymentSettings, 'push_meta_to_stripe') == 'yes') && !empty($metaItems)) {

            $metaData = [];

            foreach ($metaItems as $metaItem) {
                if ($itemValue = ArrayHelper::get($metaItem, 'item_value')) {
                    $metaData[ArrayHelper::get($metaItem, 'label', 'item')] = $itemValue;
                }
            }

            $metaData = ShortCodeParser::parse($metaData, $submission->id, $submission->response);

            $metaData = is_array($metaData) ? array_filter($metaData) : [];

            foreach ($metaData as $itemKey => $value) {
                if (is_string($value) || is_numeric($value)) {
                    $metaData[$itemKey] = wp_strip_all_tags($value);
                }
            }

            $intentMeta = array_merge($intentMeta, $metaData);
        }

        return $intentMeta;
    }

    protected function retrieveCustomerDetailsFromInvoice($invoice)
    {
        $customer = [];

        if (!empty($invoice->payment_intent->charges->data[0])) {
            $charge = $invoice->payment_intent->charges->data[0];

            $customer = $this->retrieveCustomerDetailsFromCharge($charge);

            $customerName = isset($charge->billing_details->name) &&
            !empty($charge->billing_details->name) ?
                $charge->billing_details->name : (
                isset($invoice->customer_name) &&
                !empty($invoice->customer_name) ?
                    $invoice->customer_name : ''
                );

            if (!empty($invoice->customer_email)) {
                $customer['payer_email'] = $invoice->customer_email;
            }
            if ('' !== $customerName) {
                $customer['payer_name'] = $customerName;
            }
        }

        return $customer;
    }

    protected function retrieveCustomerDetailsFromCharge($charge)
    {
        $customer = [];

        if (!empty($charge->billing_details)) {
            $customer['billing_address'] = $this->formatAddress($charge->billing_details->address);
        }

        if (!empty($charge->shipping) && !empty($charge->shipping->address)) {
            $customer['shipping_address'] = $this->formatAddress($charge->shipping->address);
        }

        if (!empty($charge->payment_method_details->card)) {
            $card = $charge->payment_method_details->card;
            $customer['card_brand'] = $card->brand;
            $customer['card_last_4'] = $card->last4;
        }

        return $customer;
    }

    // One contract for every Stripe failure, whichever path reports it: the inline flows and the delayed Checkout webhook.
    public function fireFailureHooks($submission, $transaction, $formId, $charge = false, $type = 'general')
    {
        do_action_deprecated(
            'fluentform_payment_stripe_failed',
            [
                $submission,
                $transaction,
                $formId,
                $charge,
                $type
            ],
            FLUENTFORM_FRAMEWORK_UPGRADE,
            'fluentform/payment_stripe_failed',
            'Use fluentform/payment_stripe_failed instead of fluentform_payment_stripe_failed.'
        );

        do_action('fluentform/payment_stripe_failed', $submission, $transaction, $formId, $charge, $type);

        do_action_deprecated(
            'fluentform_payment_failed',
            [
                $submission,
                $transaction,
                $formId,
                $charge,
                $type
            ],
            FLUENTFORM_FRAMEWORK_UPGRADE,
            'fluentform/payment_failed',
            'Use fluentform/payment_failed instead of fluentform_payment_failed.'
        );
        do_action('fluentform/payment_failed', $submission, $transaction, $formId, $charge, $type);
    }

    protected function handlePaymentChargeError($message, $submission, $transaction, $charge = false, $type = 'general', $error = null)
    {
        $this->fireFailureHooks($submission, $transaction, $this->form->id, $charge, $type);

        $isIndeterminate = is_wp_error($error) && 'stripe_error' === $error->get_error_code();
        if ($transaction) {
            $this->changeTransactionStatus($transaction->id, $isIndeterminate ? 'processing' : 'failed');
        }

        $this->changeSubmissionPaymentStatus($isIndeterminate ? 'pending' : 'failed');

        if ($message) {
            $logData = [
                'parent_source_id' => $submission->form_id,
                'source_type'      => 'submission_item',
                'source_id'        => $submission->id,
                'component'        => 'Payment',
                'status'           => 'error',
                'title'            => __('Stripe Payment Error', 'fluentform'),
                'description'      => $message
            ];

            do_action('fluentform/log_data', $logData);
        }

        wp_send_json([
            'errors'      => __('Stripe Error: ', 'fluentform') . $message,
            'append_data' => [
                '__entry_intermediate_hash' => Helper::getSubmissionMeta($submission->id, '__entry_intermediate_hash')
            ]
        ], 423);
    }

    protected function isCountableSubscriptionPayment($payment, $subscription)
    {
        if ($this->isTrialStartInvoice($payment, $subscription)) {
            return false;
        }

        if ($payment->payment_total > 0) {
            return true;
        }

        $invoice = (array) Helper::safeUnserialize($payment->payment_note);
        $reason = $invoice['billing_reason'] ?? null;

        return 'subscription_cycle' === $reason
            || ('subscription_create' === $reason && (!$subscription || !$subscription->trial_days));
    }

    protected function isTrialStartInvoice($payment, $subscription)
    {
        if (!$subscription || !$subscription->trial_days || 'stripe' !== $payment->payment_method) {
            return false;
        }

        $storedPayment = (array) Helper::safeUnserialize($payment->payment_note);

        if ('subscription_create' === ($storedPayment['billing_reason'] ?? null)) {
            return true;
        }

        // Match legacy invoice or browser intent data only to the saved initial invoice.
        $initialInvoice = (array) Helper::safeUnserialize($subscription->vendor_response);
        $storedId = $storedPayment['id'] ?? null;

        if (!$storedId) {
            return false;
        }

        if ('invoice' === ($storedPayment['object'] ?? null)) {
            return 0 === strcmp((string) ($initialInvoice['id'] ?? ''), (string) $storedId);
        }

        if ('payment_intent' !== ($storedPayment['object'] ?? null)) {
            return false;
        }

        $initialIntent = $initialInvoice['payment_intent'] ?? null;
        if (is_object($initialIntent) || is_array($initialIntent)) {
            $initialIntent = (array) $initialIntent;
            $initialIntent = $initialIntent['id'] ?? null;
        }

        return $initialIntent === $storedId;
    }

    public function recordSubscriptionCharge($subscription, $transactionData)
    {
        $this->setSubmissionId($subscription->submission_id);
        return $this->maybeInsertSubscriptionCharge($transactionData);
    }
}
