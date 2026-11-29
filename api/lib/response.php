<?php
// Errors use the SRS format {"error":{"code":"NOT_FOUND","message":"Patient not found."}}

class ApiError extends Exception
{
    public $status;
    public $errorCode;
    public $details;
    public $headers;

    public function __construct($status, $errorCode, $message, $details = null, $headers = [])
    {
        parent::__construct($message);
        $this->status = $status;
        $this->errorCode = $errorCode;
        $this->details = $details;
        $this->headers = $headers;
    }

    public static function notFound($message = 'Not found.')
    {
        return new ApiError(404, 'NOT_FOUND', $message);
    }

    public static function forbidden($message = 'Your role cannot do this.')
    {
        return new ApiError(403, 'FORBIDDEN', $message);
    }

    public static function conflict($message)
    {
        return new ApiError(409, 'CONFLICT', $message);
    }

    public static function validation($fields)
    {
        return new ApiError(400, 'VALIDATION_ERROR', 'Some fields are missing or invalid.', $fields);
    }
}

class Response
{
    public static function json($data, $status = 200, $headers = [])
    {
        self::send(['data' => $data], $status, $headers);
    }

    public static function created($data)
    {
        self::json($data, 201);
    }

    public static function error($status, $code, $message, $details = null, $headers = [])
    {
        $error = ['code' => $code, 'message' => $message];
        if ($details !== null) {
            $error['details'] = $details;
        }
        self::send(['error' => $error], $status, $headers);
    }

    // Anything not caught ends up here
    public static function handleException($e)
    {
        if ($e instanceof ApiError) {
            self::error($e->status, $e->errorCode, $e->getMessage(), $e->details, $e->headers);
        }

        // Real error only shows when APP_DEBUG=true
        $debug = null;
        if (Env::bool('APP_DEBUG')) {
            $debug = ['debug' => $e->getMessage(), 'at' => basename($e->getFile()) . ':' . $e->getLine()];
        }
        error_log('[BRIGID] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());

        if ($e instanceof PDOException) {
            // 23000 = duplicate or blocked by a foreign key
            if ($e->getCode() == '23000') {
                self::error(409, 'CONFLICT', 'This is a duplicate, or other records still use it.', $debug);
            }
            self::error(500, 'DATABASE_ERROR', 'The database could not complete the request.', $debug);
        }

        self::error(500, 'INTERNAL_ERROR', 'Something went wrong on the server.', $debug);
    }

    private static function send($body, $status, $headers)
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        foreach ($headers as $name => $value) {
            header("$name: $value");
        }
        echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}
