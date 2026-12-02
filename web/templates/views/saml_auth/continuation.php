<!doctype html>
<html lang="<?= htmlspecialchars(getUserLanguage(), ENT_QUOTES, 'UTF-8') ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= htmlspecialchars(t('saml.continue_sign_in'), ENT_QUOTES, 'UTF-8') ?></title>
</head>
<body>
    <main>
        <h1><?= htmlspecialchars(t('saml.continue_sign_in'), ENT_QUOTES, 'UTF-8') ?></h1>
        <form method="post" action="/auth/saml/acs">
            <input type="hidden" name="SAMLResponse" value="<?= htmlspecialchars($samlResponse, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="saml_continue" value="1">
            <button type="submit"><?= htmlspecialchars(t('saml.continue_sign_in'), ENT_QUOTES, 'UTF-8') ?></button>
        </form>
    </main>
</body>
</html>
