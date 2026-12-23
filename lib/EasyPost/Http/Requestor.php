<?php

namespace EasyPost\Http;

use DateTime;
use DateTimeZone;
use EasyPost\Constant\Constants;
use EasyPost\EasyPostClient;
use EasyPost\EasyPostObject;
use EasyPost\Exception\Api\BadRequestException;
use EasyPost\Exception\Api\ForbiddenException;
use EasyPost\Exception\Api\GatewayTimeoutException;
use EasyPost\Exception\Api\HttpException;
use EasyPost\Exception\Api\InternalServerException;
use EasyPost\Exception\Api\InvalidRequestException;
use EasyPost\Exception\Api\JsonException;
use EasyPost\Exception\Api\MethodNotAllowedException;
use EasyPost\Exception\Api\NotFoundException;
use EasyPost\Exception\Api\PaymentException;
use EasyPost\Exception\Api\RateLimitException;
use EasyPost\Exception\Api\RedirectException;
use EasyPost\Exception\Api\ServiceUnavailableException;
use EasyPost\Exception\Api\TimeoutException;
use EasyPost\Exception\Api\UnauthorizedException;
use EasyPost\Exception\Api\UnknownApiException;

class Requestor
{
    /**
     * Get the API URL.
     *
     * @param EasyPostClient $client
     * @param string $url
     * @param bool $beta
     * @return string
     */
    private static function absoluteUrl(EasyPostClient $client, string $url = '', bool $beta = false): string
    {
        if ($beta) {
            $apiBase = Constants::API_BASE . '/' . Constants::BETA_API_VERSION;
        } else {
            $apiBase = $client->getApiBase() . '/' . Constants::API_VERSION;
        }

        return "{$apiBase}{$url}";
    }

    /**
     * Converts a set of values to UTF-8 encoding.
     *
     * @param mixed $value
     * @return string
     */
    public static function utf8(mixed $value): string
    {
        if (is_string($value) && mb_detect_encoding($value, 'UTF-8', true) != 'UTF-8') {
            return (string)mb_convert_encoding($value, 'UTF-8', 'ISO-8859-1');
        }

        return $value;
    }

    /**
     * Encodes an EasyPost object and prepares the data for the request.
     *
     * @param mixed $data
     * @return mixed
     */
    private static function encodeObjects(mixed $data): mixed
    {
        if (is_null($data)) {
            return [];
        } elseif ($data instanceof EasyPostObject) {
            return ['id' => self::utf8($data->id)]; // @phpstan-ignore-line
        } elseif ($data === true) {
            return 'true';
        } elseif ($data === false) {
            return 'false';
        } elseif (is_array($data)) {
            $resource = [];
            foreach ($data as $k => $v) {
                if (!is_null($v) and ($v !== '')) {
                    $resource[$k] = self::encodeObjects($v);
                }
            }

            return $resource;
        } elseif ($data instanceof \stdClass) {
            $resource = [];
            foreach (get_object_vars($data) as $k => $v) {
                if (!is_null($v) and ($v !== '')) {
                    $resource[$k] = self::encodeObjects($v);
                }
            }

            return (object)$resource;
        } else {
            return self::utf8(strval($data));
        }
    }

    /**
     * Make a request to the EasyPost API.
     *
     * @param EasyPostClient $client
     * @param HttpMethod|string $method
     * @param string $url
     * @param mixed $params
     * @param bool $beta
     * @return mixed
     */
    public static function request(
        EasyPostClient $client,
        HttpMethod|string $method,
        string $url,
        mixed $params = null,
        bool $beta = false
    ): mixed {
        list($responseBody, $httpStatus) = self::requestRaw($client, $method, $url, $params, $beta);
        $httpBody = self::interpretResponse($responseBody, $httpStatus);

        return $httpBody;
    }

    /**
     * Internal logic required to make a request to the EasyPost API.
     *
     * @param EasyPostClient $client
     * @param HttpMethod|string $method
     * @param string $url
     * @param mixed $params
     * @param bool $beta
     * @return array<mixed>
     * @throws HttpException
     * @throws TimeoutException
     */
    private static function requestRaw(
        EasyPostClient $client,
        HttpMethod|string $method,
        string $url,
        mixed $params,
        bool $beta = false
    ): array {
        if ($method instanceof HttpMethod) {
            $method = $method->value;
        } else {
            $method = strtoupper($method);
        }
        $absoluteUrl = self::absoluteUrl($client, $url, $beta);
        $requestOptions = [
            'http_errors' => false, // we set this false here so we can do our own error handling
            'timeout' => $client->getTimeout(),
        ];
        if (in_array($method, [HttpMethod::GET->value, HttpMethod::DELETE->value])) {
            $requestOptions['query'] = $params;
        } else {
            $params = self::encodeObjects($params);
            $requestOptions['json'] = $params;
        }

        $phpVersion = phpversion();
        $osType = php_uname('s');
        $osVersion = php_uname('r');
        $osArch = php_uname('m');

        $headers = [
            'Accept' => 'application/json',
            'Authorization' => "Bearer {$client->getApiKey()}",
            'Content-Type' => 'application/json',
            'User-Agent' => 'EasyPost/v2 PhpClient/' . Constants::LIBRARY_VERSION . " PHP/$phpVersion OS/$osType OSVersion/$osVersion OSArch/$osArch", // phpcs:ignore
        ];

        $requestUuid = uniqid();
        $requestTimestamp = (float) (new DateTime('now', new DateTimeZone('UTC')))->format('U.u');
        ($client->requestEvent)([
            'method' => $method,
            'path' => $absoluteUrl,
            'headers' => $headers,
            'request_body' => $params,
            'request_timestamp' => $requestTimestamp,
            'request_uuid' => $requestUuid,
        ]);

        if ($client->mock()) {
            // If there are mock requests set, this client will ONLY make mock requests
            $mockingUtility = $client->getMockingUtility();
            $matchingRequest = $mockingUtility->findMatchingMockRequest($method, $absoluteUrl); // @phpstan-ignore-line
            if ($matchingRequest === null) {
                throw new HttpException(sprintf(Constants::NO_MATCHING_MOCK_REQUEST, $method, $absoluteUrl));
            }

            $responseBody = $matchingRequest->responseInfo->body;
            $httpStatus = $matchingRequest->responseInfo->statusCode;
            $responseHeaders = [];
        } else {
            $requestOptions['headers'] = $headers;
            try {
                $response = $client->httpClient->request($method, $absoluteUrl, $requestOptions);
            } catch (\GuzzleHttp\Exception\ConnectException $error) {
                throw new HttpException(sprintf(Constants::COMMUNICATION_ERROR, 'EasyPost', $error->getMessage()));
            }

            // Guzzle does not have a native way of catching timeout exceptions...
            // If we don't have a response at this point, it's likely due to a timeout.
            // @phpstan-ignore-next-line
            if (!isset($response)) {
                throw new TimeoutException(sprintf(Constants::NO_RESPONSE_ERROR, 'EasyPost'));
            }

            $responseBody = $response->getBody();
            $httpStatus = $response->getStatusCode();
            $responseHeaders = $response->getHeaders();
        }

        $responseTimestamp = (float) (new DateTime('now', new DateTimeZone('UTC')))->format('U.u');
        ($client->responseEvent)([
            'http_status' => $httpStatus,
            'method' => $method,
            'path' => $absoluteUrl,
            'headers' => $responseHeaders,
            'response_body' => $responseBody,
            'request_timestamp' => $requestTimestamp,
            'response_timestamp' => $responseTimestamp,
            'request_uuid' => $requestUuid,
        ]);

        return [$responseBody, $httpStatus];
    }

    /**
     * Interpret the response body we receive from the API.
     *
     * @param string $httpBody
     * @param int $httpStatus
     * @return mixed
     * @throws JsonException
     */
    public static function interpretResponse(string $httpBody, int $httpStatus): mixed
    {
        if ($httpBody === '' && $httpStatus >= 200 && $httpStatus < 300) {
            return null;
        }

        try {
            $response = json_decode($httpBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new JsonException(
                "Invalid response body from API: HTTP Status: ({$httpStatus}) {$httpBody}",
                $httpStatus,
                $httpBody
            );
        }

        if ($httpStatus < 200 || $httpStatus >= 300) {
            if (!is_array($response)) {
                throw new JsonException(
                    "Invalid response body from API: HTTP Status: ({$httpStatus}) {$httpBody}",
                    $httpStatus,
                    $httpBody
                );
            }

            self::handleApiError($httpBody, $httpStatus, $response);
        }

        return $response;
    }

    /**
     * Handles API errors returned from EasyPost.
     *
     * @param string|null $httpBody
     * @param int $httpStatus
     * @param array<mixed> $response
     * @throws BadRequestException
     * @throws GatewayTimeoutException
     * @throws InternalServerException
     * @throws InvalidRequestException
     * @throws JsonException
     * @throws MethodNotAllowedException
     * @throws NotFoundException
     * @throws PaymentException
     * @throws RateLimitException
     * @throws RedirectException
     * @throws ServiceUnavailableException
     * @throws TimeoutException
     * @throws UnauthorizedException
     * @throws UnknownApiException
     */
    public static function handleApiError(?string $httpBody, int $httpStatus, array $response): void
    {
        if (!isset($response['error'])) {
            throw new JsonException(
                "Invalid response object from API: HTTP Status: ({$httpStatus}) {$httpBody})",
                $httpStatus,
                $httpBody
            );
        }

        $errorMessageList = [];
        $errorMessage = $response['error']['message'];
        $message = is_string($errorMessage) ? $errorMessage :
            self::traverseJsonElement($errorMessage, $errorMessageList);

        if ($httpStatus >= 300 && $httpStatus < 400) {
            throw new RedirectException($message, $httpStatus, $httpBody);
        }

        switch ($httpStatus) {
            case 400:
                $errorType = BadRequestException::class;
                break;
            case 401:
                $errorType = UnauthorizedException::class;
                break;
            case 402:
                $errorType = PaymentException::class;
                break;
            case 403:
                $errorType = ForbiddenException::class;
                break;
            case 404:
                $errorType = NotFoundException::class;
                break;
            case 405:
                $errorType = MethodNotAllowedException::class;
                break;
            case 408:
                $errorType = TimeoutException::class;
                break;
            case 422:
                $errorType = InvalidRequestException::class;
                break;
            case 429:
                $errorType = RateLimitException::class;
                break;
            case 500:
                $errorType = InternalServerException::class;
                break;
            case 503:
                $errorType = ServiceUnavailableException::class;
                break;
            case 504:
                $errorType = GatewayTimeoutException::class;
                break;
            default:
                $errorType = UnknownApiException::class;
                break;
        }

        throw new $errorType($message, $httpStatus, $httpBody);
    }

    /**
     * Recursively traverses a JSON element to extract error messages and returns them as a comma-separated string.
     *
     * @param mixed $errorMessage
     * @param array<string> $messagesList
     * @return string
     */
    private static function traverseJsonElement(mixed $errorMessage, array &$messagesList): string
    {
        switch (gettype($errorMessage)) {
            case 'array':
                foreach ($errorMessage as $value) {
                    self::traverseJsonElement($value, $messagesList);
                }
                break;
            case 'object':
                foreach ($errorMessage as $value) { // @phpstan-ignore-line
                    self::traverseJsonElement($value, $messagesList);
                }
                break;
            default:
                $messagesList[] = strval($errorMessage);
                break;
        }

        return implode(', ', $messagesList);
    }
}
