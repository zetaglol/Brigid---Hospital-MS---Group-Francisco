<?php
// Finds the route then checks login (401) -> role (403) -> rate limit (429) -> handler
// How to use it is in README.md (Writing an endpoint)

class Router
{
    private $routes = [];

    public function get($path, $handler, $roles = [], $public = false, $bucket = 'general')
    {
        $this->add('GET', $path, $handler, $roles, $public, $bucket);
    }

    public function post($path, $handler, $roles = [], $public = false, $bucket = 'general')
    {
        $this->add('POST', $path, $handler, $roles, $public, $bucket);
    }

    public function put($path, $handler, $roles = [], $public = false, $bucket = 'general')
    {
        $this->add('PUT', $path, $handler, $roles, $public, $bucket);
    }

    public function patch($path, $handler, $roles = [], $public = false, $bucket = 'general')
    {
        $this->add('PATCH', $path, $handler, $roles, $public, $bucket);
    }

    public function delete($path, $handler, $roles = [], $public = false, $bucket = 'general')
    {
        $this->add('DELETE', $path, $handler, $roles, $public, $bucket);
    }

    private function add($method, $path, $handler, $roles, $public, $bucket)
    {
        // So typos like 'frontdesk' error out right away
        foreach ($roles as $role) {
            if (!in_array($role, Auth::ROLES)) {
                throw new Exception("Unknown role '$role' on $method $path");
            }
        }

        // /patients/{id} turns into #^/patients/(?P<id>[^/]+)$#
        $regex = '#^' . preg_replace('#\{(\w+)\}#', '(?P<$1>[^/]+)', $path) . '$#';

        $this->routes[] = [
            'method' => $method,
            'regex' => $regex,
            'handler' => $handler,
            'roles' => $roles,
            'public' => $public,
            'bucket' => $bucket,
        ];
    }

    public function dispatch($method, $uri)
    {
        // Only keep whats after /api/v1, ex. /patients/3
        $path = rawurldecode(parse_url($uri, PHP_URL_PATH));
        $pos = strpos($path, '/api/v1/');
        if ($pos === false) {
            throw ApiError::notFound('No such endpoint.');
        }
        $path = '/' . trim(substr($path, $pos + strlen('/api/v1/')), '/');

        $allowed = [];
        foreach ($this->routes as $route) {
            if (!preg_match($route['regex'], $path, $matches)) {
                continue;
            }
            if ($route['method'] != $method) {
                $allowed[] = $route['method'];
                continue;
            }

            $req = new Request($method, $path);
            foreach ($matches as $key => $value) {
                if (is_string($key)) {
                    $req->params[$key] = $value;
                }
            }

            $req->user = Auth::user(!($method === 'GET' && $path === '/alerts'));
            if (!$route['public']) {
                if (!$req->user) {
                    throw new ApiError(401, 'UNAUTHENTICATED', 'Please log in first.');
                }
                if (count($route['roles']) > 0 && !in_array($req->user['role'], $route['roles'])) {
                    throw ApiError::forbidden();
                }
                // Release the session before an external call so alert polling can continue.
                session_write_close();
                RateLimiter::hit($req->user['id'], $route['bucket']);
            }

            Response::json($route['handler']($req));
        }

        if (count($allowed) > 0) {
            $allowed = implode(', ', array_unique($allowed));
            throw new ApiError(405, 'METHOD_NOT_ALLOWED', "Use one of: $allowed.", null, ['Allow' => $allowed]);
        }
        throw ApiError::notFound('No such endpoint.');
    }
}
