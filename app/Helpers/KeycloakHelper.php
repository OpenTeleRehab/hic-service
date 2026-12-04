<?php

namespace App\Helpers;

use Carbon\Carbon;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

define("KEYCLOAK_TOKEN_URL", env('KEYCLOAK_URL') . '/auth/realms/' . env('KEYCLOAK_REAMLS_NAME') . '/protocol/openid-connect/token');
define("KEYCLOAK_USER_URL", env('KEYCLOAK_URL') . '/auth/admin/realms/' . env('KEYCLOAK_REAMLS_NAME') . '/users');
define("KEYCLOAK_GROUPS_URL", env('KEYCLOAK_URL') . '/auth/admin/realms/' . env('KEYCLOAK_REAMLS_NAME') . '/groups');
define("KEYCLOAK_EXECUTE_EMAIL", '/execute-actions-email?client_id=' . env('KEYCLOAK_BACKEND_CLIENT') . '&redirect_uri=' . env('REACT_APP_BASE_URL'));

define("GADMIN_KEYCLOAK_TOKEN_URL", env('KEYCLOAK_URL') . '/auth/realms/' . env('GADMIN_KEYCLOAK_REAMLS_NAME') . '/protocol/openid-connect/token');

/**
 * Class KeycloakHelper
 * @package App\Helpers
 */
class KeycloakHelper
{
    const GADMIN_ACCESS_TOKEN = 'gadmin_access_token';

    /**
     * @return mixed|null
     */
    public static function getKeycloakAccessToken()
    {
        $response = Http::asForm()->post(KEYCLOAK_TOKEN_URL, [
            'grant_type' => 'password',
            'client_id' => env('KEYCLOAK_BACKEND_CLIENT'),
            'client_secret' => env('KEYCLOAK_BACKEND_SECRET'),
            'username' => env('KEYCLOAK_BACKEND_USERNAME'),
            'password' => env('KEYCLOAK_BACKEND_PASSWORD')
        ]);

        if ($response->successful()) {
            $result = $response->json();
            return $result['access_token'];
        }
        return null;
    }

    /**
     * @return mixed|null
     */
    public static function getGAdminKeycloakAccessToken()
    {
        $access_token = Cache::get(self::GADMIN_ACCESS_TOKEN);

        if ($access_token) {
            $token_arr = explode('.', $access_token);
            $token_obj = json_decode(JWT::urlsafeB64Decode($token_arr[1]), true);
            $token_exp_at = $token_obj['exp'];
            $current_timestamp = Carbon::now()->timestamp;
            if ($current_timestamp > $token_exp_at) {
                return self::generateKeycloakToken(KEYCLOAK_TOKEN_URL, env('KEYCLOAK_BACKEND_SECRET'), self::GADMIN_ACCESS_TOKEN);
            }
        }

        return self::generateKeycloakToken(KEYCLOAK_TOKEN_URL, env('KEYCLOAK_BACKEND_SECRET'), self::GADMIN_ACCESS_TOKEN);
    }

    /**
     * @param string $url
     * @param string $client_secret
     * @param string $cache_key
     *
     * @return void
     */
    private static function generateKeycloakToken($url, $client_secret, $cache_key)
    {
        $response = Http::asForm()->post(GADMIN_KEYCLOAK_TOKEN_URL, [
            'grant_type' => 'password',
            'client_id' => env('KEYCLOAK_BACKEND_CLIENT'),
            'client_secret' => env('GADMIN_KEYCLOAK_BACKEND_SECRET'),
            'username' => env('KEYCLOAK_LIBRARY_USERNAME'),
            'password' => env('KEYCLOAK_LIBRARY_PASSWORD')
        ]);

        if ($response->successful()) {
            $result = $response->json();

            Cache::forever($cache_key, $result['access_token']);

            return $result['access_token'];
        }

        return null;
    }

    /**
     * @param string $username
     * @param string $password
     *
     * @return \Illuminate\Http\Client\Response
     */
    public static function getLoginUser($username, $password)
    {
        return Http::asForm()->post(KEYCLOAK_TOKEN_URL, [
            'grant_type' => 'password',
            'client_id' => env('KEYCLOAK_BACKEND_CLIENT'),
            'client_secret' => env('KEYCLOAK_BACKEND_SECRET'),
            'username' => $username,
            'password' => $password,
        ]);
    }

    /**
     * @param string $token
     * @param string $url
     * @param string $password
     * @param bool $isTemporary
     *
     * @return bool
     */
    public static function resetUserPassword($token, $url, $password, $isTemporary = true)
    {
        $response = Http::withToken($token)->put($url . '/reset-password', [
            'value' => $password,
            'type' => 'password',
            'temporary' => $isTemporary
        ]);
        if ($response->successful()) {
            return true;
        }
        return false;
    }

    /**
     * @param string $token
     * @param string $url
     *
     * @return bool
     */
    public static function deleteUser($token, $url)
    {
        $response = Http::withToken($token)->delete($url);

        if ($response->successful()) {
            return true;
        }

        return false;
    }

    /**
     * @param string $role
     *
     * @return bool
     */
    public static function hasRealmRole($role)
    {
        $decodedToken = json_decode(Auth::token(), true);
        $authRoles = $decodedToken['realm_access']['roles'];
        if (in_array($role, $authRoles)) {
            return true;
        }
        return false;
    }

    /**
     * @return string
     */
    public static function getUserUuid()
    {
        $decodedToken = json_decode(Auth::token(), true);
        return $decodedToken['sub'];
    }

    /**
     * @return array
     */
    public static function getUserGroup()
    {
        $authUser = Auth::user();
        $userGroupUrl = KEYCLOAK_USER_URL . '/' . $authUser->keycloak_user_uuid . '/groups';
        $token = self::getKeycloakAccessToken();
        $response = Http::withToken($token)->get($userGroupUrl);
        $userGroups = [];
        if ($response->successful()) {
            $groups = $response->json();
            foreach ($groups as $group) {
                array_push($userGroups, $group['name']);
            }
        }

        return $userGroups;
    }

    /**
     * @param string $token
     *
     * @return array
     */
    public static function getUserGroups($token)
    {
        $response = Http::withToken($token)->get(KEYCLOAK_GROUPS_URL);
        $userGroups = [];
        if ($response->successful()) {
            $groups = $response->json();
            foreach ($groups as $group) {
                $userGroups[$group['name']] = $group['id'];
            }
        }

        return $userGroups;
    }

    /**
     * @param \App\Models\User $user
     * @param string $password
     * @param bool $isTemporaryPassword
     * @param string $userGroup
     *
     * @return false|mixed|string
     * @throws \Exception
     */
    public static function createUser($user, $password, $isTemporaryPassword, $userGroup)
    {
        $token = self::getKeycloakAccessToken();
        if ($token) {
            try {
                $response = Http::withToken($token)->withHeaders([
                    'Content-Type' => 'application/json'
                ])->post(KEYCLOAK_USER_URL, [
                    'username' => $user->email,
                    'email' => $user->email,
                    'enabled' => true,
                    'firstName' => $user->first_name,
                    'lastName' => $user->last_name,
                ]);

                if ($response->successful()) {
                    $createdUserUrl = $response->header('Location');
                    $lintArray = explode('/', $createdUserUrl);
                    $userKeycloakUuid = end($lintArray);
                    $isCanSetPassword = true;
                    if ($password) {
                        $isCanSetPassword = KeycloakHelper::resetUserPassword(
                            $token,
                            $createdUserUrl,
                            $password,
                            $isTemporaryPassword
                        );
                    }
                    $isCanAssignUserToGroup = self::assignUserToGroup($token, $createdUserUrl, $userGroup);

                    if ($isCanSetPassword && $isCanAssignUserToGroup) {
                        $federatedDomains = array_map(fn($d) => strtolower(trim($d)), explode(',', env('FEDERATED_DOMAINS', '')));
                        $email = strtolower($user->email);

                        if (Str::endsWith($email, $federatedDomains)) {
                            $emailSendingData = [
                                'name' => "$user->last_name $user->first_name",
                                'link' => env('REACT_APP_BASE_URL')
                            ];

                            Mail::send('federatedUser.mail', $emailSendingData, function ($message) use ($email) {
                                $message->to($email)->subject('Welcome to OpenTeleRehab');
                            });
                        } else {
                            self::sendEmailToNewUser($userKeycloakUuid);
                        }
                        return $userKeycloakUuid;
                    }
                }
            } catch (\Exception $e) {
                throw new \Exception($e->getMessage());
            }
        }
        throw new \Exception('no_token');
    }

    /**
     * @param string $token
     * @param string $userUrl
     * @param string $userGroup
     * @param false $isUnassigned
     *
     * @return bool
     */
    public static function assignUserToGroup($token, $userUrl, $userGroup, $isUnassigned = false)
    {
        $userGroups = KeycloakHelper::getUserGroups($token);
        $url = $userUrl . '/groups/' . $userGroups[$userGroup];
        if ($isUnassigned) {
            $response = Http::withToken($token)->delete($url);
        } else {
            $response = Http::withToken($token)->put($url);
        }
        if ($response->successful()) {
            return true;
        }
        return false;
    }

    /**
     * @param string $userId
     *
     * @return \Illuminate\Http\Client\Response
     */
    public static function sendEmailToNewUser($userId)
    {
        $token = KeycloakHelper::getKeycloakAccessToken();
        $url = KEYCLOAK_USER_URL . '/' . $userId . KEYCLOAK_EXECUTE_EMAIL;
        $response = Http::withToken($token)->put($url, ['UPDATE_PASSWORD']);

        return $response;
    }

    /**
     * Retrieve a Keycloak user by username.
     *
     * This method queries the Keycloak Admin API to find a user that matches
     * the provided username. It returns the first matching user object or null
     * if no user is found or the request fails.
     *
     * @param  string  $username  The username of the user to retrieve.
     * @return array|null  Returns the user data as an associative array, or null if not found.
     */
    public static function getUserByUsername(string $username)
    {
        $token = self::getKeycloakAccessToken();

        $response = Http::withToken($token)
            ->get(KEYCLOAK_USER_URL, [
                'username' => $username,
                'exact' => 'true'
            ]);

        if (!$response->successful()) {
            return null;
        }

        $users = $response->json();

        return !empty($users) ? $users[0] : null;
    }

    /**
     * Update or set custom attributes for a Keycloak user by username.
     *
     * This method fetches the user by username, merges the provided attributes
     * with any existing user attributes, and sends an update request to the
     * Keycloak Admin API. Returns true on success or false if the user
     * is not found or the update request fails.
     *
     * @param  string  $username    The username of the user whose attributes will be updated.
     * @param  array   $attributes  An associative array of attributes to add or update.
     * @return bool  Returns true if the update was successful, false otherwise.
     */
    public static function setUserAttributes(string $username, array $attributes): bool
    {
        $token = KeycloakHelper::getKeycloakAccessToken();

        $keycloakUser = KeycloakHelper::getUserByUsername($username);

        if (!$keycloakUser) {
            return false;
        }

        $url = KEYCLOAK_USER_URL . '/' . $keycloakUser['id'];

        $existingAttributes = $keycloakUser['attributes'] ?? [];
        $keycloakUser['attributes'] = array_merge($existingAttributes, $attributes);

        $updateResponse = Http::withToken($token)
            ->put($url, $keycloakUser);

        if (!$updateResponse->successful()) {
            return false;
        }

        return true;
    }

    /**
     * Retrieve the credentials for a specific Keycloak user.
     *
     * This method calls the Keycloak Admin API to fetch all stored credentials
     * (e.g., passwords, OTP configurations) associated with a given user ID.
     *
     * @param  string  $userId  The Keycloak user ID.
     * @return array|null  Returns an array of credentials, or null if the request fails.
     */
    public static function getUserCredential(string $userId): ?array
    {
        $token = KeycloakHelper::getKeycloakAccessToken();

        $endPoint = KEYCLOAK_USER_URL . '/' . $userId . '/credentials';

        $response = Http::withToken($token)->get($endPoint);

        if (!$response->successful()) {
            return null;
        }

        return $response->json();
    }

    /**
     * Delete a specific type of credential (e.g., OTP, password) for a Keycloak user.
     *
     * This method finds the credential matching the given type and deletes it
     * from the user's Keycloak account using the Admin API.
     *
     * @param  string  $userId  The Keycloak user ID.
     * @param  string  $type    The credential type to delete (e.g. 'otp', 'password').
     * @return bool  Returns true if the credential was deleted successfully, false otherwise.
     */
    public static function deleteUserCredentialByType(string $username, string $type): bool
    {
        $token = KeycloakHelper::getKeycloakAccessToken();

        $keycloakUser = KeycloakHelper::getUserByUsername($username);

        if (!$keycloakUser) return false;

        $userId = $keycloakUser['id'];

        $credentials = self::getUserCredential($userId);

        if (empty($credentials)) {
            return false;
        }

        $credential = collect($credentials)->firstWhere('type', $type);

        if (!$credential || empty($credential['id'])) {
            return true;
        }

        $endpoint = KEYCLOAK_USER_URL . '/' . $userId . '/credentials/' . $credential['id'];

        $response = Http::withToken($token)->delete($endpoint);

        return $response->successful();
    }

    /**
     * @param string $username
     * @param array $data
     *
     * @return bool
     * @throws \Exception
     */
    public static function updateUser(string $username, array $data)
    {
        $token = self::getKeycloakAccessToken();

        if ($token) {
            try {
                $user = self::getUserByUsername($username);

                if (!$user) {
                    return false;
                }

                $url = KEYCLOAK_USER_URL . '/' . $user['id'];

                if (isset($data['attributes'])) {
                    $data['attributes'] = array_merge($user['attributes'] ?? [], $data['attributes']);
                }

                $response = Http::withToken($token)->put($url, $data);

                return $response->successful();
            } catch (\Exception $e) {
                throw new \Exception($e->getMessage());
            }
        }

        throw new \Exception('no_token');
    }

    /**
     * Sync a user's name, and locale when a language code is given, to Keycloak.
     *
     * Call it after saving the user, inside the same DB transaction: it throws when
     * Keycloak rejects the update, so the transaction rolls back. It does nothing when
     * the name did not change and no language code is given.
     *
     * @param \App\Models\User $user the user, already saved
     * @param string|null $languageCode locale to set, e.g. "en"; null leaves the locale unchanged
     * @param string $errorMessage message of the exception thrown on failure
     * @return void
     * @throws \Exception
     */
    public static function syncUserProfile(
        \App\Models\User $user,
        ?string $languageCode = null,
        string $errorMessage = 'error_message.user_update'
    ): void {
        if (!$user->wasChanged(['first_name', 'last_name']) && empty($languageCode)) {
            return;
        }

        $data = [
            'firstName' => $user->first_name,
            'lastName' => $user->last_name,
        ];

        if (!empty($languageCode)) {
            $data['attributes'] = ['locale' => [$languageCode]];
        }

        if (!self::updateUser($user->email, $data)) {
            throw new \Exception($errorMessage);
        }
    }

    /**
     * Get the time the current user last signed in to Keycloak (the auth_time claim of the access token).
     * It stays the same across token refreshes, so it only changes on a real new login.
     *
     * @return \Carbon\Carbon
     */
    public static function getAuthTime()
    {
        $decodedToken = json_decode(Auth::token(), true);

        if (empty($decodedToken['auth_time'])) {
            return now();
        }

        return Carbon::createFromTimestamp($decodedToken['auth_time'], config('app.timezone'));
    }
}
