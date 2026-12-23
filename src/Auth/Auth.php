<?php

namespace Lkt\Auth;

use Lkt\Config\Settings\UserSettings;
use Lkt\Enums\AccessTokenPurpose;
use Lkt\Factory\Instance\Enums\RetrieveDataMode;
use Lkt\Factory\Instance\Item;
use Lkt\Factory\Schemas\Schema;
use Lkt\Generated\LktUserWhere;
use Lkt\Http\Router;
use Lkt\Instances\LktAccessToken;
use Lkt\Instances\LktAuthenticationLog;
use Lkt\Instances\LktPushDevice;
use Lkt\Instances\LktUser;
use Lkt\Locale\Locale;
use Lkt\Translations\Translations;
use Lkt\Users\Enums\UserAuthenticationMode;
use Lkt\Users\Enums\UserStatus;

class Auth
{
    public static function authenticate(string $username, string $password, string|null $deviceId = null, string|null $devicePlatform = null, string|null $appVersion = null): null|LktUser|Item
    {
        $schema = Schema::get(UserSettings::$authComponent);
        $query = $schema->getQueryBuilder()
            ->andStringEqual('password', $password);

        if (UserSettings::$authMode === UserAuthenticationMode::Email) {
            $query->andStringEqual('email', $username);

        } elseif (UserSettings::$authMode === UserAuthenticationMode::Identifier) {
            $query->andStringEqual('credential_id', $username);

        } elseif (UserSettings::$authMode === UserAuthenticationMode::Dynamic) {
            $query->andWhere(LktUserWhere::stringEndsLike('email', $username)->orStringEqual('credential_id', $username));
        }

        $user = $schema->getOne($query);

        if ($user) {
            // @todo Improve status check
            $status = UserStatus::tryFrom($user->retrieveValue('status', [], RetrieveDataMode::Raw));
            if ($status instanceof UserStatus && !in_array($status->value, [UserStatus::Archived->value, UserStatus::Blocked->value])) {
                $_SESSION['user'] = (int)$user?->getIdColumnValue();
                Auth::setupSignedUserLocale($user);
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

    public static function signIn(Item $item): void
    {
        $_SESSION['user'] = $item->getIdColumnValue();
    }

    public static function signOut(Item $item): void
    {
        $_SESSION['user'] = 0;
        session_destroy();

        $accessToken = LktAccessToken::fromUser($item, AccessTokenPurpose::Identifier);
        if ($accessToken) $accessToken->delete();
    }

    public static function setupSignedUserLocale(Item $item): void
    {
        if ($item->getIdColumnValue() !== static::getSignedInUserId()) return;

        $lang = $item->retrieveValue('preferredLanguage');
        if (!$lang) $lang = 'en';
        Locale::setLangCode($lang);
        Translations::setLang($lang);
    }

    public static function generateChangePasswordAccessToken(Item $item, \DateTime $expiresAt): LktAccessToken
    {
        return LktAccessToken::createChangePasswordAccessToken($item, $expiresAt);
    }

    public static function generateIdentifierAccessToken(Item $item, \DateTime $expiresAt): LktAccessToken
    {
        return LktAccessToken::createIdentifierAccessToken($item, $expiresAt);
    }

    public static function getActiveIdentifierAccessToken(Item $item, \DateTime $expiresAt): LktAccessToken
    {
        return LktAccessToken::getActiveIdentifierAccessToken($item, $expiresAt);
    }
}