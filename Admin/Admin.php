<?php
declare(strict_types=1);

namespace Mage\Admin;

use Illuminate\Support\Collection as Items;
use Mage\Support\Query;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\User\Model\ResourceModel\User\Collection;
use Magento\User\Model\User;
use Magento\User\Model\UserFactory;

/**
 * People who work in the admin panel. The user is the login (text) or the ID (integer).
 */
class Admin
{
    public static function query(): Query
    {
        return new Query(\Mage::create(Collection::class));
    }

    public static function find(int|string $id): ?User
    {
        $user = \Mage::get(UserFactory::class)->create()->load($id, is_string($id) ? 'username' : null);

        return $user->getId() ? $user : null;
    }

    public static function findOrFail(int|string $id): User
    {
        return self::find($id) ?? throw new NoSuchEntityException(__('There is no admin user %1', $id));
    }

    /**
     * Admin::create('anna', 'anna@example.com', 'Strong-pass-1', 'Anna', 'Bond', role: 'Managers')
     */
    public static function create(
        string $login,
        string $email,
        string $password,
        string $firstName,
        string $lastName,
        string $role = 'Administrators'
    ): User {
        $user = \Mage::get(UserFactory::class)->create()->setData([
            'username' => $login, 'email' => $email, 'password' => $password,
            'firstname' => $firstName, 'lastname' => $lastName, 'is_active' => 1, 'role_id' => self::roleId($role),
        ]);
        $user->save();

        return self::findOrFail((int)$user->getId());
    }

    public static function setPassword(int|string $id, string $password): void
    {
        $user = self::findOrFail($id)->setPassword($password);
        // one of the last passwords again
        $errors = $user->validate();
        if ($errors !== true) {
            throw new LocalizedException(__(implode(' ', array_map('strval', $errors))));
        }
        $user->save();
    }

    public static function setRole(int|string $id, string $role): void
    {
        self::findOrFail($id)->setRoleId(self::roleId($role))->save();
    }

    /**
     * The user stays but cannot log in
     */
    public static function disable(int|string $id): void
    {
        self::findOrFail($id)->setIsActive(0)->save();
    }

    public static function enable(int|string $id): void
    {
        self::findOrFail($id)->setIsActive(1)->save();
    }

    public static function delete(int|string $id): void
    {
        self::findOrFail($id)->delete();
    }

    /**
     * @return Items ID => name
     */
    public static function roles(): Items
    {
        return \Mage::table('authorization_role')->where('role_type', 'G')->orderBy('role_id')
            ->pluck('role_name', 'role_id');
    }

    private static function roleId(string $role): int
    {
        $id = self::roles()->search($role);

        return $id === false
            ? throw new NoSuchEntityException(
                __('There is no role "%1". Possible: %2', $role, self::roles()->implode(', '))
            )
            : (int)$id;
    }
}
