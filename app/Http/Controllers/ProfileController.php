<?php

namespace App\Http\Controllers;

use App\Helpers\KeycloakHelper;
use App\Http\Resources\UserResource;
use App\Models\User;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

define("KEYCLOAK_USERS", env('KEYCLOAK_URL') . '/auth/admin/realms/' . env('KEYCLOAK_REAMLS_NAME') . '/users');

class ProfileController extends Controller
{
    /**
     * @return UserResource
     */
    public function getUserProfile()
    {
        $user = Auth::user();
        $data = ['last_login' => KeycloakHelper::getAuthTime()];
        // Update enabled to true when first login.
        if (!$user->last_login) {
            $data['enabled'] = true;
        }
        $user->update($data);

        return new UserResource($user);
    }

    /**
     * @param Request $request
     *
     * @return array|bool[]
     */
    public function updatePassword(Request $request)
    {
        $user = Auth::user();
        $password = $request->input('current_password');
        $userResponse = KeycloakHelper::getLoginUser($user->email, $password);
        if ($userResponse->successful()) {
            // TODO: use own user token.
            $token = KeycloakHelper::getKeycloakAccessToken();
            $userUrl = KEYCLOAK_USERS . '/' . KeycloakHelper::getUserUuid();
            $newPassword = $request->input('new_password');
            $isCanSetPassword = KeycloakHelper::resetUserPassword(
                $token,
                $userUrl,
                $newPassword,
                false
            );

            if ($isCanSetPassword) {
                return ['success' => true];
            }

            return ['success' => false, 'message' => 'error_message.cannot_change_password'];
        }

        return ['success' => false, 'message' => 'error_message.wrong_password'];
    }

    /**
     * @param Request $request
     *
     * @return array
     */
    public function updateUserProfile(Request $request)
    {
        try {
            DB::transaction(function () use ($request) {
                $data = $request->all();

                $user = User::findOrFail(Auth::id());

                $user->update([
                    'first_name'  => $data['first_name'],
                    'last_name'   => $data['last_name'],
                    'gender'      => $data['gender'],
                    'language_id' => $data['language_id'],
                ]);

                KeycloakHelper::syncUserProfile($user, $data['language_code'] ?? null);
            });
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }

        return ['success' => true, 'message' => 'success_message.profile_update'];
    }

    /**
     * @return array
     */
    public function updateLastAccess()
    {
        try {
            $user = Auth::user();
            $user->update([
                'last_login' => KeycloakHelper::getAuthTime(),
                'enabled' => true,
            ]);
            return ['success' => true, 'message' => 'Successful'];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
}
