<?php

class SalesForce
{
    use Helpers;

    // A card and subscription with no charge yet. Salesforce must create the
    // Donation for it but no Payment: its Payment comes with PayPlus's first charge.
    const SIGNUP_ORIGIN = 'Web Recurring Signup';

    /**
     * Where to ask for a token, or '' if this method is not set up for this environment.
     */
    protected function getSalesforceLoginUri(string $method): string {
        $production = getSalesforceEnvType() === 'production';

        if ($method !== 'client_credentials') {
            return $production ? 'https://login.salesforce.com' : 'https://test.salesforce.com';
        }

        // Client credentials are accepted only at the org's own My Domain address.
        $host = (string) preg_replace('#^https://#', '', (string) get_option('sf_my_domain', ''));

        // A test site must never write to the real org, nor the live site to a sandbox.
        $sandbox = substr($host, -strlen('.sandbox.my.salesforce.com')) === '.sandbox.my.salesforce.com';

        return isSalesforceMyDomainHost($host) && $sandbox !== $production ? 'https://' . $host : '';
    }

    /**
     * @param string $error why it failed, safe to log and show: never a credential
     * @return object|false
     */
    protected function auth(?string $method = null, string &$error = '') {
        $method = $method ?? getSalesforceAuthMethod();
        $error = '';
        $loginUri = $this->getSalesforceLoginUri($method);
        $params = getSalesforceParams($method);

        if (isCopyOfLiveSite()) {
            $error = 'this is a copy of the live site, so it may not use the real Salesforce. Set Environment Type to Testing here';
        } elseif ($loginUri === '') {
            $error = 'the My Domain address is missing, or does not match the Environment Type';
        } elseif (in_array('', array_map('strval', $params), true)) {
            $error = 'some of the credentials are empty';
        } else {
            try {
                $answer = json_decode((string) $this->httpRequest($loginUri . '/services/oauth2/token', $params));

                if (is_object($answer) && !empty($answer->access_token) && !empty($answer->instance_url)) {
                    return $answer;
                }

                $error = 'Salesforce refused: ' . sanitize_text_field(($answer->error ?? 'no reason given') . ' ' . ($answer->error_description ?? ''));
            } catch (Exception $e) {
                $error = $e->getMessage();
            }
        }

        debug_log('Error', "ERROR: Salesforce login ({$method}) failed: {$error}");

        return false;
    }

    /**
     * @return string '' if Salesforce accepted the saved credentials, else the reason
     */
    public function testConnection(string $method): string {
        $error = '';

        return $this->auth($method, $error) === false ? $error : '';
    }

    public function SendLead($data) {
        // Identified by donation id only: the Case payload holds the donor's
        // name, email, phone, ID number and card token.
        $this->log([
            'step' => 'SendLead',
            'message' => 'init',
            'Web_ID__c' => $data['Web_ID__c'] ?? null,
            'Origin' => $data['Origin'] ?? null,
        ]);

        $response = (object) [
            'status' => 'failed',
        ];

        $authParams = $this->auth();

        if($authParams === false) {
            $response->error = 'auth failed! (345)';

            $this->log([
                'step' => 'SendLead',
                'message' => $response->error,
            ]);

            return $response;
        }

        try {
            $salesforce_result = $this->httpRequest($authParams->instance_url . '/services/data/v54.0/sobjects/Case/', json_encode($data), [
                'Content-type: application/json',
                "Authorization: {$authParams->token_type} {$authParams->access_token}",
            ], true);
        } catch (Exception $e) {
            $response->error = $e->getMessage();

            $this->log([
                'step' => 'SendLead',
                'message' => $response->error,
            ]);

            return $response;
        }

        $decoded = json_decode((string) $salesforce_result);

        // Salesforce answers an error with a non-empty body too, so only a record id counts.
        if (is_object($decoded) && !empty($decoded->id)) {
            $response->status = 'succeeded';
            $response->content = $decoded;
        } elseif (!empty($data['Web_Event_Key__c']) && is_array($decoded) && ($decoded[0]->errorCode ?? '') === 'DUPLICATE_VALUE') {
            // An earlier attempt may have got through and only its answer been lost. A
            // duplicate can be on another unique field too, so only that Case proves it.
            $existing = $this->caseIdWithKey($authParams, $data['Web_Event_Key__c']);

            if ($existing !== '') {
                $response->status = 'succeeded';
                $response->content = (object) ['id' => $existing];
            } else {
                $response->error = 'Salesforce reported a duplicate, but no Case has this key';
            }
        } else {
            $response->error = 'unexpected answer from Salesforce';
        }

        $this->log([
            'step' => 'SendLead',
            'message' => 'Raw SalesForce Response: ' . $salesforce_result,
        ]);

        if (strpos($salesforce_result, 'Error ID:') !== false) {
            wp_mail('ilona.b@cloudtech-apps.com', 'SalesForce returned error to wordpress-571309-4806948.cloudwaysapps.com', $salesforce_result);
        }

        return $response;
    }

    /**
     * @return string the id of the Case holding this key, or '' if none could be found
     */
    protected function caseIdWithKey($authParams, string $key): string {
        try {
            $result = $this->httpRequest(
                $authParams->instance_url . '/services/data/v54.0/sobjects/Case/Web_Event_Key__c/' . rawurlencode($key) . '?fields=Id,Web_Event_Key__c',
                '',
                ["Authorization: {$authParams->token_type} {$authParams->access_token}"],
                true,
                null,
                'GET'
            );
        } catch (Exception $e) {
            return '';
        }

        $case = json_decode((string) $result);

        return is_object($case) && !empty($case->Id) && ($case->Web_Event_Key__c ?? '') === $key ? (string) $case->Id : '';
    }

    /**
     * Whether PayPlus's lookup says this donation was approved. It has said so for
     * donors with no charge at all, so this is a reason for a person to look, never
     * proof of a payment. A reused number can bring back another donation's payment.
     */
    protected function lookupClaimsPayment($transaction, $donation): bool {
        if (!isset($transaction->status) || $transaction->status !== 'approved') {
            return false;
        }

        $page = (string) ($transaction->page_request_uid ?? '');

        return $page === '' || empty($donation->page_request_uid) || $page === $donation->page_request_uid;
    }

    public function SendLeadByDonation($donationID, $donation = null, $send_unsuccessful_transactions = false) {
        global $wpdb;
        
        // Before anything is changed: a copy holds real donations it must not send, count
        // as failed, or email about.
        if (isCopyOfLiveSite()) {
            return 'Not sent: this is a copy of the live site';
        }

        $SUCCESS_STATE = 1;
        $FINAL_FAILURE_STATE = 2;
        $MAX_RETRY_STATE = 4;
        
        // FIX: use prefixed table name
        $table_name = $wpdb->prefix . 'green_donations';
    
    
        $this->log([
            'step' => 'SendLeadByDonation',
            'message' => 'init, $donationID: ' . $donationID,
        ]);
    
        // Always the current row: a callback may have landed since the job selected it,
        // and what Salesforce is told depends on what is true now.
        $donation = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM `$table_name` WHERE id = %d",
                $donationID
            )
        );
    
        if (!$donation) {
            $this->log([
                'step' => 'SendLeadByDonation',
                'message' => "Donation not found: {$donationID}",
            ]);
    
            return 'Donation not found';
        }
    
        // Already successful
        if (!empty($donation->sale_f_id)) {
            $this->log([
                'step' => 'SendLeadByDonation',
                'message' => 'transaction already transmitted to sf, ignoring. (352)',
            ]);
    
            $wpdb->update(
                $table_name,
                ['transmited_to_sf' => $SUCCESS_STATE],
                ['id' => $donationID]
            );
    
            return 'transaction already transmitted to sf, ignoring. (352)';
        }
    
        $state = (int) $donation->transmited_to_sf;
    
        // Permanently failed
        if ($state === $FINAL_FAILURE_STATE) {
            $this->log([
                'step' => 'SendLeadByDonation',
                'message' => 'Max attempts reached, skipping',
            ]);
    
            return 'Max attempts reached';
        }
    
        // Invalid state -> reset to new
        if ($state < 0 || $state > $MAX_RETRY_STATE) {
            $state = 0;
        }
    
        $PayPlusApi = new PayPlus();
    
        $return_only_successful_transactions = !$send_unsuccessful_transactions;
    
        try {
            $ipn_data = $PayPlusApi->getIpnData(
                $donationID,
                $return_only_successful_transactions
            );
        } catch (Exception $e) {
            debug_log('Error', 'ERROR: PayPlus lookup failed for donation ' . (int) $donationID . ': ' . $e->getMessage());
            $ipn_data = (object) [];
        }
    
        debug_log('Panic', "In SendLeadByDonation before ipn_data check");
        if (isset($ipn_data->status) && $ipn_data->status === 'class-failed') {
            debug_log('Panic', "In SendLeadByDonation ipn_data check return false");
            //return false; //$PayPlusApi->getIpnData already logged this error
            // instead, we will set the ipn_data to an empty object
            $ipn_data = (object) [];    
        }
        debug_log('Panic', "In SendLeadByDonation after ipn_data check");
    
        $data = $this->prepareData($ipn_data, $donation);

        // Without a signed callback this cannot be sent as a donation, and sending it as
        // a lead could put a donor who paid on a placeholder Donation and a call list. So
        // it waits for a person, on the donations page, unless one already released it.
        if (
            $data['Origin'] === 'Web Lead'
            && empty($donation->registered_at)
            && ($donation->lead_review ?? '') !== GreenDonationPayments::LEAD_RELEASED
            && $this->lookupClaimsPayment($ipn_data, $donation)
        ) {
            GreenDonationPayments::holdForLeadReview((int) $donationID);

            return 'Held for a person to review';
        }

        $SalesForceResponse = $this->SendLead($data);
    
        // -----------------------------
        // HANDLE FAILURE
        // -----------------------------
        if (
            !$SalesForceResponse ||
            !isset($SalesForceResponse->status) ||
            $SalesForceResponse->status !== 'succeeded'
        ) {
    
            if ($state === 0) {
                // First failure
                $nextState = $MAX_RETRY_STATE;
            } else {
                // Count down toward final failure state
                $nextState = max(
                    $FINAL_FAILURE_STATE,
                    $state - 1
                );
            }

            if ($nextState === $FINAL_FAILURE_STATE) {
                GreenDonationPayments::notifyAdmins("donation {$donationID}: every attempt to send it to Salesforce failed, so it is not recorded there. It is listed on the donations page for 30 days: once the cause is fixed in Salesforce, send it again from there, or mark it as recorded by hand.");
            }
    
            $wpdb->update(
                $table_name,
                ['transmited_to_sf' => $nextState],
                ['id' => $donationID]
            );
    
            $this->log([
                'step' => 'SendLeadByDonation',
                'message' => "Salesforce failed, new state: {$nextState}",
                '$SalesForceResponse' => $SalesForceResponse,
            ]);
    
            return "Salesforce failed, new state: {$nextState}";
        }
    
        // -----------------------------
        // SUCCESS
        // -----------------------------
        $salesForceId = !empty($SalesForceResponse->content->id) ? $SalesForceResponse->content->id : 0;
    
        $this->log([
            'step' => 'SendLeadByDonation',
            'message' => 'Sent to Salesforce',
            '$salesForceId' => $salesForceId,
        ]);
    
        $wpdb->update(
            $table_name,
            [
                'sale_f_id' => $salesForceId,
                'transmited_to_sf' => $SUCCESS_STATE,
                'sf_origin' => $data['Origin'],
            ],
            ['id' => $donationID]
        );
    
        return $SalesForceResponse;
    }
    
    /**
     * The amount column holds shekels and agorot ("50.00") since payments are
     * verified. Whole amounts go to Salesforce exactly as before ("50"); only a
     * donation with agorot sends them ("50.5").
     */
    protected function amountForSalesforce($amount) {
        if ($amount === null || $amount === '' || !is_numeric($amount)) {
            return $amount;
        }

        return rtrim(rtrim(sprintf('%.2f', (float) $amount), '0'), '.');
    }

    /**
     * What a Case says this donation is. Only what the website itself confirmed
     * counts: PayPlus's lookup says "approved" for donors who were never charged.
     */
    protected function caseOrigin($donation): string {
        if (!empty($donation->payment_verified_at)) {
            return 'Web Donation';
        }
        if (!empty($donation->registered_at) && salesforceHandlesSignups()) {
            return self::SIGNUP_ORIGIN;
        }
        return 'Web Lead';
    }

    /**
     * The same key on every attempt, so Salesforce's unique field refuses a repeat
     * rather than opening a second Case, and a second Donation with it.
     */
    protected function caseKey($donation): string {
        return 'donation-' . (!empty($donation->page_request_uid)
            ? $donation->page_request_uid
            : $donation->id . '-' . strtotime($donation->date));
    }

    protected function prepareData($transaction, $donation): array
    {
        $this->log([
            'step' => 'prepareData',
            'donation id' => $donation->id ?? null,
            'transaction status' => $transaction->status ?? null,
        ]);

        $origin = $this->caseOrigin($donation);
        $paid = $origin === 'Web Donation';
        $signup = $origin === self::SIGNUP_ORIGIN;

        // Salesforce's lead flow puts whatever it is given on a placeholder Donation, and
        // a payment ID there would attach the donor's real charges to it. So a lead says
        // nothing about any card or subscription, even for a sign-up PayPlus has registered.
        $hasCard = $paid || $signup;

        // PayPlus's lookup is keyed by a number that has been reused: only a confirmed
        // payment's own page is taken from it.
        $lookupPage = (string) ($transaction->page_request_uid ?? '');
        if (!$paid || ($lookupPage !== '' && !empty($donation->page_request_uid) && $lookupPage !== $donation->page_request_uid)) {
            $transaction = (object) [];
        }

        // Salesforce finds a donor's charges by this id, so it must be the subscription's:
        // never a transaction's, which is only ever one charge.
        $subscription = !empty($donation->recurring_uid) ? $donation->recurring_uid : ($transaction->uid ?? '');
        $customer = !empty($donation->customer_uid) ? $donation->customer_uid : ($transaction->customer_uid ?? '');
        $page = !empty($donation->page_request_uid) ? $donation->page_request_uid : ($transaction->page_request_uid ?? '');
        // A sign-up's amount is what the donor chose. Nothing has been paid, so the
        // amount column, which holds what was paid, stays empty.
        $amount = $signup ? $donation->expected_amount_agorot / 100 : $donation->amount;

        $tourist = ( $donation->tourist == 1 );
        $debit = ( $donation->card_type == 3 );
		// adding igul letova - Ofer Or 13-1-2025 ( + PERSON_ID__c & Igul_letova__c in the return
        $igul_letova = ( $donation->igul_letova == 1 );
        $timestamp = strtotime($donation->date);
        $sfDate = $timestamp ? date("Y-m-d\TH:i:s\Z", $timestamp) : null;

        $case = [
            'Page_Requset_Uid__c' => $hasCard ? $page : '',
            'recurring_payment_uid__c' => $hasCard ? $subscription : '',
            "customer_uid__c" => $hasCard ? $customer : '',
            "Web_Date__c" => $sfDate,
            "Subject" => "תרומה חדשה באתר",
            "type" => "תרומה מהאתר",
            "Status" => "New",
            "Origin" => $origin,
            "Web_ID__c" => $donation->id,
            "Web_Page_ID__c" => $donation->page_id,
            "Web_payment_type__c" => $donation->payment_type,
            "Web_first_name__c" => $donation->first_name,
            "Web_last_name__c" => $donation->last_name,
            "Web_Form_Email__c" => $donation->email,
            "Web_Form_Phone__c" => $donation->phone,
            "Web_amount__c" => $this->amountForSalesforce($amount),
            "Web_Token__c" => $hasCard ? $donation->token : '',
            "Web_exp__c" => $hasCard ? $donation->exp : '',
            "Web_response__c" => $donation->response,
            "CC_Last_4_Digits__c" => $hasCard ? $donation->last_four : '',
            "CC_Card_Type__c" => $hasCard ? $donation->ccval : '',
            "CC_Tourist__c" => $hasCard && $tourist,
            "CC_Debit__c" => $debit,
            "PERSON_ID__c" => $donation->id_number,
            "Igul_letova__c" => $igul_letova,
            "Web_Shovar__c" => $paid ? $donation->shovar : '',
            "Web_Receipt_Number__c" => $transaction->invoice_docu_number ?? '',
            "Web_Receipt__c" => $transaction->invoice_original_url ?? '',
            "utm_campaign__c" => $donation->utm_campaign,
            "utm_content__c" => $donation->utm_content,
            "utm_medium__c" => $donation->utm_medium,
            "utm_source__c" => $donation->utm_source,
            "utm_term__c" => $donation->utm_term,
        ];

        if (salesforceHandlesSignups()) {
            $case['Web_Event_Key__c'] = $this->caseKey($donation);
        }

        return $case;
    }
}