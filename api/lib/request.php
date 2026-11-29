<?php
// What the handler gets: $req->id(), $req->param('x'), $req->query('x'), $req->input('x'), $req->user

class Request
{
    public $method;
    public $path;
    public $params = [];
    public $body = [];
    public $user = null;

    public function __construct($method, $path)
    {
        $this->method = $method;
        $this->path = $path;

        if ($method != 'GET') {
            $raw = file_get_contents('php://input');
            $type = isset($_SERVER['CONTENT_TYPE']) ? $_SERVER['CONTENT_TYPE'] : '';

            if ($raw != '' && strpos($type, 'application/json') !== false) {
                $this->body = json_decode($raw, true);
                if (!is_array($this->body)) {
                    throw new ApiError(400, 'INVALID_JSON', 'The request body is not valid JSON.');
                }
            } else {
                $this->body = $_POST;
            }
        }
    }

    public function param($name)
    {
        return isset($this->params[$name]) ? $this->params[$name] : null;
    }

    // For {id} in the url, has to be a positive number
    public function id($name = 'id')
    {
        $value = $this->param($name);
        if (!ctype_digit((string) $value) || (int) $value < 1) {
            throw new ApiError(400, 'INVALID_ID', "'$name' must be a positive whole number.");
        }
        return (int) $value;
    }

    public function query($name, $default = null)
    {
        $value = $_GET[$name] ?? $default;
        if ($value !== null && !is_string($value)) {
            throw ApiError::validation([$name => 'Enter a single value.']);
        }
        return $value === null ? null : trim($value);
    }

    public function input($name, $default = null)
    {
        if (!isset($this->body[$name])) {
            return $default;
        }
        $value = $this->body[$name];
        return is_string($value) ? trim($value) : $value;
    }

    // 400 if any field is missing or blank
    public function require($fields)
    {
        $missing = [];
        foreach ($fields as $field) {
            $value = $this->input($field);
            if ($value === null || $value === '' || $value === []) {
                $missing[$field] = 'is required';
            }
        }
        if (count($missing) > 0) {
            throw ApiError::validation($missing);
        }
    }

    public function role()
    {
        return $this->user ? $this->user['role'] : null;
    }
}
