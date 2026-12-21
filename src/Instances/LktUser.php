<?php

namespace Lkt\Instances;

use Lkt\Config\Settings\UserSettings;
use Lkt\Enums\AccessTokenPurpose;
use Lkt\Factory\Instance\Interfaces\Item;
use Lkt\Factory\Instantiator\Enums\CrudOperation;
use Lkt\Factory\Schemas\Enums\AccessPolicyEndOfLife;
use Lkt\Factory\Schemas\Schema;
use Lkt\Generated\GeneratedLktUser;
use Lkt\Generated\LktUserWhere;
use Lkt\Http\DTO\GrantedPermsAttempt;
use Lkt\Http\Enums\AccessLevel;
use Lkt\Http\Router;
use Lkt\Locale\Locale;
use Lkt\Translations\Translations;
use Lkt\Users\Enums\RoleCapability;
use Lkt\Users\Enums\UserAuthenticationMode;
use Lkt\Users\Interfaces\SessionUserInterface;

class LktUser extends GeneratedLktUser implements SessionUserInterface
{
    const COMPONENT = 'lkt-user';

    protected bool $pendingLocaleSetup = true;

    public function hasAdminAccess(): bool
    {
        return $this->isAdministrator() || count($this->getAdminRoles()) > 0;
    }

    public function signIn(): static
    {
        $_SESSION['user'] = $this->getId();
        return $this;
    }

    public function signOut(): static
    {
        $_SESSION['user'] = 0;
        session_destroy();
        return $this->revokeIdentifierAccessToken();
    }

    public function setupSignedUserLocale(): static
    {
        if (!$this->pendingLocaleSetup || $this->getId() !== static::getSignedInUserId()) return $this;

        $lang = $this->getPreferredLanguage();
        Locale::setLangCode($lang);
        Translations::setLang($lang);
        $this->pendingLocaleSetup = false;
        return $this;
    }

    /**
     * @deprecated use Auth::authenticate instead
     * @param string $username
     * @param string $password
     * @param string|null $deviceId
     * @param string|null $devicePlatform
     * @param string|null $appVersion
     * @return static|null
     */
    public static function authenticate(string $username, string $password, string|null $deviceId = null, string|null $devicePlatform = null, string|null $appVersion = null): ?static
    {
        $query = static::getQueryBuilder()
            ->andPasswordEqual($password);

        if (UserSettings::$authMode === UserAuthenticationMode::Email) {
            $query->andEmailEqual($username);

        } elseif (UserSettings::$authMode === UserAuthenticationMode::Identifier) {
            $query->andCredentialIdentifierEqual($username);

        } elseif (UserSettings::$authMode === UserAuthenticationMode::Dynamic) {
            $query->andWhere(LktUserWhere::emailEqual($username)->orCredentialIdentifierEqual($username));
        }

        $user = static::getOne($query);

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

    /**
     * @deprecated use Auth::rememberPassword instead
     * @param string $username
     * @return static|null
     * @throws \Lkt\Factory\Schemas\Exceptions\SchemaNotDefinedException
     */
    public static function rememberPassword(string $username): ?static
    {
        $schema = Schema::get(static::COMPONENT);
        $query = $schema->getQueryBuilder()
            ->andStringEqual('email', $username);

        $user = static::getOne($query);

        if ($user) {
            LktAuthenticationLog::logRememberPassword($username, $user);

        } else {
            $_SESSION['user'] = 0;
            LktAuthenticationLog::logRememberPassword($username);
        }

        return $user;
    }

    /**
     * @deprecated use Auth::ableToSignUp instead
     * @param string $username
     * @return bool
     * @throws \Lkt\Factory\Schemas\Exceptions\SchemaNotDefinedException
     */
    public static function ableToSignUp(string $username): bool
    {
        $schema = Schema::get(static::COMPONENT);
        $user = static::getOne($schema->getQueryBuilder()->andStringEqual('email', $username));
        LktAuthenticationLog::logSignUp($username, $user);
        return !is_object($user);
    }

    /**
     * @deprecated use Auth::getSignedInUserId instead
     * @return int
     */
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

    /**
     * @deprecated use Auth::getSignedInUser instead
     * @return static|null
     * @throws \Lkt\Factory\Schemas\Exceptions\InvalidComponentException
     * @throws \Lkt\Factory\Schemas\Exceptions\SchemaNotDefinedException
     */
    public static function getSignedInUser(): ?static
    {
        $id = static::getSignedInUserId();
        if ($id <= 0) return null;
        $instance = static::getInstance($id);
        if ($instance->isAnonymous()) return null;
        return $instance;
    }

    /**
     * @deprecated use Auth::signedIn instead
     * @return bool
     */
    public static function signedIn(): bool
    {
        return static::getSignedInUserId() > 0;
    }

    public function changePassword(string $password): static
    {
        return $this
            ->setAccessPolicy('change-password')
            ->feedAndSave(['password' => $password])
            ->save();
    }

    public function hasAppPermission(string $component, string $permission, Item|null $instance = null): bool
    {
        $roles = $this->getAppRoles();
        // Use anonymous role in order to check for ensured perms
        if (count($roles) === 0) return LktUserRole::getInstance()->hasPermission($component, $permission, $instance, false);

        foreach ($roles as $role) {
            if ($role->hasPermission($component, $permission, $instance, false)) return true;
        }
        return false;
    }

    public function hasAdminPermission(string $component, string $permission, Item|null $instance = null): bool
    {
        if ($this->isAdministrator()) return true;
        if (!$this->hasAdminAccess()) return false;
        foreach ($this->getAdminRoles() as $role) {
            if ($role->hasPermission($component, $permission, $instance, true)) return true;
        }
        return false;
    }

    public function getAppCapability(string $component, string $permission, Item|null $instance = null):? RoleCapability
    {
        $roles = $this->getAppRoles();
        // Use anonymous role in order to check for ensured perms
        if (count($roles) === 0) return LktUserRole::getInstance()->getDefinedRoleCapability($component, $permission, $instance, false);

        foreach ($roles as $role) {
            $capability = $role->getDefinedRoleCapability($component, $permission, $instance, false);
            if ($capability) return $capability;
        }
        return null;
    }

    public function getAdminCapability(string $component, string $permission, Item|null $instance = null):? RoleCapability
    {
        if (!$this->hasAdminAccess()) return null;
        foreach ($this->getAdminRoles() as $role) {
            $capability = $role->getDefinedRoleCapability($component, $permission, $instance, true);
            if ($capability) return $capability;
        }
        return null;
    }

    public function attemptToGrantPermissions(AccessLevel $accessLevel, string $component, GrantedPermsAttempt $grantedPermsAttempt, Item|null $instance = null): array
    {
        $r = [];

        switch ($grantedPermsAttempt->type) {
            case 'simple':
                $permissions = $grantedPermsAttempt->publicPerms;
                break;

            case 'per-access-level':
                if ($accessLevel === AccessLevel::OnlyAdminUsers) {
                    $permissions = $grantedPermsAttempt->adminPerms;

                } else if ($accessLevel === AccessLevel::OnlyLoggedUsers) {
                    $permissions = $grantedPermsAttempt->loggedPerms;

                } else {
                    $permissions = $grantedPermsAttempt->publicPerms;
                }
                break;

        }

        // Test perms which must be tested before granted
        foreach ($permissions as $i => $grantedPerm) {

            // Determine which perms are gonna be tested
            // (it can be the array key (if string), or (if numeric array key) the array value or an array of string at array value)
            $testedPerm = is_numeric($i) ? $grantedPerm : $i;
            $testedPerms = [];
            if (is_array($testedPerm)) $testedPerms = $testedPerm;
            else $testedPerms[] = $testedPerm;

            // Determine which perms are gonna be granted
            // It can be a single perm or an array of perms
            $grantedPerms = [];
            if (is_array($grantedPerm)) $grantedPerms = $grantedPerm;
            else $grantedPerms[] = $grantedPerm;

            // Test permissions differently if it's an admin route or not
            if ($accessLevel === AccessLevel::OnlyAdminUsers) {
                foreach ($testedPerms as $testedPerm) {
                    if ($this->hasAdminPermission($component, $testedPerm, $instance)) {
                        foreach ($grantedPerms as $grantedPerm) $r[] = $grantedPerm;
                    }
                }
            } else {
                foreach ($testedPerms as $testedPerm) {
                    if ($this->hasAppPermission($component, $testedPerm, $instance)) {
                        foreach ($grantedPerms as $grantedPerm) $r[] = $grantedPerm;
                    }
                }
            }
        }

        return $r;
    }

    public function generateChangePasswordAccessToken(\DateTime $expiresAt): LktAccessToken
    {
        return LktAccessToken::createChangePasswordAccessToken($this, $expiresAt);
    }

    public function generateIdentifierAccessToken(\DateTime $expiresAt): LktAccessToken
    {
        return LktAccessToken::createIdentifierAccessToken($this, $expiresAt);
    }

    public function getActiveIdentifierAccessToken(\DateTime $expiresAt): LktAccessToken
    {
        return LktAccessToken::getActiveIdentifierAccessToken($this, $expiresAt);
    }

    public function revokeIdentifierAccessToken(): static
    {
        $accessToken = LktAccessToken::fromUser($this, AccessTokenPurpose::Identifier);
        if ($accessToken) $accessToken->delete();
        return $this;
    }

    protected function prepareCrudData(array $data, CrudOperation|null $operation = null): array
    {
        if ($this->isAnonymous() && $this->accessPolicy->name === 'admin') {
            $this->setAccessPolicy('create', AccessPolicyEndOfLife::UntilNextWrite);
        }

        return $data;
    }
}