<?php

require_once __DIR__ . '/../repositories/MyPhoneRepository.php';

/**
 * Live Contacts & Favorites page (/contacts).
 * Renders templates/views/contacts/index.php with assets/js/contacts.js.
 * Access uses the my_phone module permission.
 */
class ContactsController extends BaseController
{
    public static function index(): void
    {
        requireLogin();
        static::requireModule('my_phone', 'view');

        $user = getCurrentUser();
        $userId = (int) ($user['id'] ?? 0);
        $snapshot = MyPhoneRepository::getContactsSnapshot($userId);

        $page_title = t('contacts.title');
        static::renderPage('contacts/index', [
            'user' => $user,
            'currentUserId' => $userId,
            'contacts' => $snapshot['contacts'],
            'externalFavorites' => MyPhoneRepository::getExternalFavorites($userId),
            'counts' => $snapshot['counts'],
            'canChat' => hasModulePermission('chat', 'view'),
        ], ['title' => $page_title]);
    }
}
