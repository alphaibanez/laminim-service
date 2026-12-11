<?php

namespace Lkt\Auth;

use Lkt\Config\Settings\UserSettings;
use Lkt\Enums\AccessTokenPurpose;
use Lkt\Factory\Instance\Item;
use Lkt\Factory\Schemas\Schema;
use Lkt\Generated\LktUserWhere;
use Lkt\Http\Router;
use Lkt\Instances\LktAccessToken;
use Lkt\Instances\LktAuthenticationLog;
use Lkt\Instances\LktPushDevice;
use Lkt\Instances\LktUser;
use Lkt\Users\Enums\UserAuthenticationMode;

class Auth
{
    public static function authenticate(string $username, string $password, string|null $deviceId = null, string|null $devicePlatform = null, string|null $appVersion = null): null|LktUser|Item
    {
        $schema = Schema::get(UserSettings::$authComponent);
        $query = $schema->getQueryBuilder()
            ->andPasswordEqual($password);

        if (UserSettings::$authMode === UserAuthenticationMode::Email) {
            $query->andEmailEqual($username);

        } elseif (UserSettings::$authMode === UserAuthenticationMode::Identifier) {
            $query->andCredentialIdentifierEqual($username);

        } elseif (UserSettings::$authMode === UserAuthenticationMode::Dynamic) {
            $query->andWhere(LktUserWhere::emailEqual($username)->orCredentialIdentifierEqual($username));
        }

        $user = $schema->getOne($query);

        if ($user) {
            if (!($user->statusIsArchived() || $user->statusIsBlocked())) {
                $_SESSION['user'] = (int)$user?->getId();
                $user->setupSignedUserLocale();
                LktAuthenticationLog::logSuccessSignInAttempt($username, $user);

                if ($deviceId) {
                    LktPushDevice::logUserSignIn($user, $deviceId, $devicePlatform, $appVersion);
                }

            } else {
                $user = null;
                $_SESSION['user'] = 0;
                LktAuthenticationLog::logInvalidSignInAttempt($username, $password, $user);
            }

        } else {
            $_SESSION['user'] = 0;
            LktAuthenticationLog::logInvalidSignInAttempt($username, $password);
        }

        return $user;
    }

    public static function rememberPassword(string $username): null|LktUser|Item
    {
        $schema = Schema::get(UserSettings::$authComponent);
        $query = $schema->getQueryBuilder()
            ->andStringEqual('email', $username);

        $user = $schema->getOne($query);

        if ($user) {
            LktAuthenticationLog::logRememberPassword($username, $user);

        } else {
            $_SESSION['user'] = 0;
            LktAuthenticationLog::logRememberPassword($username);
        }

        return $user;
    }

    public static function ableToSignUp(string $username): bool
    {
        $schema = Schema::get(UserSettings::$authComponent);
        $query = $schema->getQueryBuilder()->andStringEqual('email', $username);
        $user = $schema->getOne($query);
        LktAuthenticationLog::logSignUp($username, $user);
        return !is_object($user);
    }

    public static function getSignedInUserId(): int
    {
        $id = (int)$_SESSION['user'];

        $token = Router::getBearerToken();
        if ($token) {
            $accessToken = LktAccessToken::fromToken($token, AccessTokenPurpose::Identifier);
            if ($accessToken) {
                $id = $accessToken->getUserId();
            }
        }

        if ((!isset($_SESSION['user']) || !$_SESSION['user']) && $id > 0) $_SESSION['user'] = $id;

        return $id;
    }

    public static function getSignedInUser(): null|LktUser|Item
    {
        $id = static::getSignedInUserId();
        if ($id <= 0) return null;

        $schema = Schema::get(UserSettings::$authComponent);
        $instance = $schema->getItemInstance($id);
        if ($instance->isAnonymous()) return null;
        return $instance;
    }

    public static function signedIn(): bool
    {
        return static::getSignedInUserId() > 0;
    }
}