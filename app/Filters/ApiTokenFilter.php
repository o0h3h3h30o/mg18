<?php

namespace App\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Shared-secret guard for the chapter ingest API.
 *
 * The token lives in .env as CHAPTER_API_TOKEN. While that value is empty the
 * filter lets everything through, so the token can be rolled out on the
 * crawler side first and switched on here afterwards without an outage.
 */
class ApiTokenFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        $expected = (string) env('CHAPTER_API_TOKEN', '');

        if ($expected === '') {
            return; // not configured yet - same behaviour as before
        }

        $given = $this->tokenFromRequest($request);

        if ($given === '' || !hash_equals($expected, $given)) {
            // 'error', not 'warning': the production log threshold is 4, so a
            // warning would be dropped and rejected calls would leave no trace.
            log_message('error', sprintf(
                'API token rejected: path=%s ip=%s',
                $request->getUri()->getPath(),
                $request->getIPAddress()
            ));

            return service('response')
                ->setStatusCode(401)
                ->setJSON(['status' => 0, 'msg' => 'Invalid or missing API token']);
        }
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
    }

    /**
     * Accept the token four ways so the caller can use whichever is easiest.
     */
    private function tokenFromRequest(RequestInterface $request): string
    {
        $header = trim($request->getHeaderLine('X-Api-Token'));
        if ($header !== '') {
            return $header;
        }

        $auth = trim($request->getHeaderLine('Authorization'));
        if (stripos($auth, 'bearer ') === 0) {
            $bearer = trim(substr($auth, 7));
            if ($bearer !== '') {
                return $bearer;
            }
        }

        $query = $request->getGet('token');
        if (is_string($query) && trim($query) !== '') {
            return trim($query);
        }

        $body = (string) $request->getBody();
        if ($body !== '') {
            $json = json_decode($body, true);
            if (is_array($json) && isset($json['token']) && is_string($json['token'])) {
                return trim($json['token']);
            }
        }

        return '';
    }
}
