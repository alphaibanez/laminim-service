<?php

namespace Lkt\Http;

use Lkt\Auth\Auth;
use Lkt\Config\Settings\UserSettings;
use Lkt\Factory\Schemas\Enums\AccessPolicyEndOfLife;
use Lkt\Factory\Schemas\Exceptions\DuplicatedValueException;
use Lkt\Factory\Schemas\Schema;
use function Lkt\__;
use function Lkt\Tools\Parse\clearInput;

class AuthHttp
{
    public static function checkPassword(array $params = []): Response
    {
        $user = Auth::getSignedInUser();
        $password = clearInput($params['password']);

        $schema = Schema::get(UserSettings::$authComponent);
        $query = $schema->getQueryBuilder()
            ->andIntegerEqual('id', $user->getIdColumnValue())
            ->andStringEqual('password', $password);

        $match = $schema->getOne($query);

        if (!$match) {
            Notification::sendFailToast(['text' => __('notifications.invalidPassword')]);
            return Response::notFound();
        }

        return Response::ok();
    }

    public static function changePassword(array $params = []): Response
    {
        $user = Auth::getSignedInUser();
        $password = clearInput($params['newPassword']);
        $originalPassword = $user->retrieveValue('password');
        $user->assignValue('password', $password);
        $newPassword = $user->retrieveValue('password');
        if ($originalPassword === $newPassword) {
            Notification::sendFailToast(['text' => __('notifications.newPasswordEqualToCurrent')]);
            return Response::badRequest();
        }
        $user->save();
        Notification::sendSuccessToast(['text' => __('notifications.successSave')]);
        return Response::ok();
    }

    public static function signUp(array $params): Response
    {
        if (!Auth::ableToSignUp($params['email'])) {
            Notification::sendFailToast(['text' => __('notifications.failSignUp')]);
            return Response::badRequest();
        }

        $schema = Schema::get(UserSettings::$authComponent);
        $instance = $schema->getItemInstance();
        try {
            $instance
                ->setAccessPolicy('sign-up', AccessPolicyEndOfLife::UntilNextWrite)
                ->feedAndSave($params);

        } catch (DuplicatedValueException $e) {
            Notification::sendFailToast(['text' => __('notifications.failSave')]);
            return Response::badRequest();
        }

        // @todo support for welcome email

        Auth::signIn($instance);

        Notification::sendSyncAppResource(true, false);
        Notification::sendSuccessToast(['text' => __('notifications.successSignUp')]);
        return Response::ok();
    }


    public static function signOut($params = []): Response
    {
        $user = Auth::getSignedInUser();
        $user->signOut();
        return Response::ok();
    }

}