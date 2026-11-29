<?php
// PayPal Orders v2. Only the back end calls PayPal, keys stay in .env
// Keys are in developer.paypal.com > Apps & Credentials > Sandbox

function paypalBaseUrl()
{
    return 'https://api-m.sandbox.paypal.com';
}

// Gets an access token using client id + secret, reused for the rest of the request
function paypalToken()
{
    static $token = null;
    if ($token) {
        return $token;
    }

    if (!Env::has('PAYPAL_CLIENT_ID') || !Env::has('PAYPAL_CLIENT_SECRET')) {
        throw new ApiError(500, 'PAYPAL_NOT_CONFIGURED', 'PayPal keys are not set in .env yet.');
    }

    $ch = curl_init(paypalBaseUrl() . '/v1/oauth2/token');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, 'grant_type=client_credentials');
    curl_setopt($ch, CURLOPT_USERPWD, Env::get('PAYPAL_CLIENT_ID') . ':' . Env::get('PAYPAL_CLIENT_SECRET'));
    curl_setopt($ch, CURLOPT_TIMEOUT, 10); // NFR-02
    $result = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    $data = json_decode((string) $result, true);
    if ($status != 200 || empty($data['access_token'])) {
        $message = $curlError ? $curlError : 'token request returned HTTP ' . $status;
        logApiCall('paypal', 'get_token', null, $status, false, $message);
        throw new ApiError(500, 'PAYPAL_ERROR', 'Could not connect to PayPal. Check the keys in .env or try again.');
    }

    $token = $data['access_token'];
    return $token;
}

// Returns [http status, json]. Status 0 means PayPal didnt answer
function paypalRequest($method, $path, $body = null, $requestId = null)
{
    try {
        $token = paypalToken();
    } catch (ApiError $error) {
        return [0, ['name' => $error->errorCode]];
    }
    $headers = ['Authorization: Bearer ' . $token, 'Content-Type: application/json'];
    if ($requestId !== null) {
        $headers[] = 'PayPal-Request-Id: ' . $requestId;
    }
    $ch = curl_init(paypalBaseUrl() . $path);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    } elseif ($method == 'POST') {
        curl_setopt($ch, CURLOPT_POSTFIELDS, '{}');
    }

    $result = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return [$status, json_decode((string) $result, true)];
}

// Gets the error name from PayPal, ex. ORDER_NOT_APPROVED
function paypalErrorName($data)
{
    if (isset($data['details'][0]['issue'])) {
        return $data['details'][0]['issue'];
    }
    return isset($data['name']) ? $data['name'] : 'no response';
}

// Logs every Google/PayPal call in api_logs so we can check what failed. Dont log keys
function logApiCall($provider, $action, $referenceId, $httpStatus, $success, $error = null)
{
    DB::run('INSERT INTO api_logs (provider, action, reference_id, http_status, success, error_message)
             VALUES (?, ?, ?, ?, ?, ?)',
        [$provider, $action, $referenceId, $httpStatus ?: null, $success ? 1 : 0, $error ? substr($error, 0, 255) : null]);
}
