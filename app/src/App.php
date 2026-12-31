<?php

declare(strict_types=1);

namespace Santa;

use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

/** HTTP front: sessions, CSRF, routing and the page handlers. */
final class App
{
    private Environment $twig;
    private string $lang;
    private ?array $user = null;

    public function __construct(private Config $config, private Repo $repo, private Mailer $mailer, string $appDir)
    {
        $this->twig = new Environment(new FilesystemLoader($appDir . '/templates'), ['autoescape' => 'html', 'strict_variables' => false]);
        $this->twig->addFunction(new TwigFunction('t', fn (string $key, array $p = []) => I18n::t($this->lang, $key, $p)));
        $this->twig->addGlobal('langs', I18n::LANGS);
        // escape the text, then turn http(s) links into safe clickable links
        $this->twig->addFilter(new \Twig\TwigFilter('linkify', static function (?string $text): string {
            $safe = htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

            return (string) preg_replace_callback('~https?://[^\s<>"\']+~u', static function (array $m): string {
                $url = rtrim($m[0], '.,;:!?)');
                $tail = substr($m[0], strlen($url));

                return '<a href="' . $url . '" target="_blank" rel="noopener noreferrer nofollow">' . $url . '</a>' . $tail;
            }, $safe);
        }, ['is_safe' => ['html']]));
    }

    public function run(): void
    {
        $https = ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
        session_name('santa');
        session_set_cookie_params(['lifetime' => 60 * 60 * 24 * 90, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
        ini_set('session.gc_maxlifetime', (string) (60 * 60 * 24 * 90));
        $sessions = $this->config->dataDir . '/sessions';
        if (is_dir($sessions) || @mkdir($sessions, 0700, true)) {
            session_save_path($sessions);
        }
        session_start();

        header('X-Robots-Tag: noindex, nofollow');
        header('Referrer-Policy: same-origin');
        header('X-Frame-Options: DENY');
        header('Cache-Control: no-store');

        if (isset($_SESSION['uid'])) {
            $this->user = $this->repo->userById((int) $_SESSION['uid']);
            // a session belongs to one account: if it was deleted (and its id reused), the session ends
            if ($this->user === null || !hash_equals((string) ($_SESSION['login'] ?? ''), (string) $this->user['login'])
                || !hash_equals((string) ($_SESSION['pw'] ?? ''), self::passwordMark($this->user))) {
                $this->user = null;
                $_SESSION = [];
                session_regenerate_id(true);
            }
        }
        // ?lang= on a link (e.g. an invite in a chosen language) sticks for visitors who are not logged in
        $linkLang = (string) ($_GET['lang'] ?? '');
        if ($this->user === null && in_array($linkLang, I18n::LANGS, true)) {
            setcookie('lang', $linkLang, ['expires' => time() + 60 * 60 * 24 * 365, 'path' => '/', 'samesite' => 'Lax', 'httponly' => true]);
            $_COOKIE['lang'] = $linkLang;
        }
        $this->lang = $this->user['lang'] ?? I18n::detect($_COOKIE['lang'] ?? null, $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '');

        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $path = rawurldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');

        $token = (string) ($_SESSION['csrf'] ?? '');
        if ($method === 'POST' && ($token === '' || !hash_equals($token, (string) ($_POST['csrf'] ?? '')))) {
            $this->flash('error.csrf');
            $this->redirect(preg_match('#^/g/\d+#', $path, $g) ? $g[0] : (in_array($path, ['/logout', '/release/seen'], true) ? '/' : $path));
        }

        $routes = [
            ['GET', '#^/$#', 'home'],
            ['GET', '#^/groups$#', 'groups'],
            ['POST', '#^/g/(\d+)/name$#', 'groupName'],
            ['GET|POST', '#^/login$#', 'login'],
            ['GET|POST', '#^/register$#', 'register'],
            ['POST', '#^/logout$#', 'logout'],
            ['GET|POST', '#^/forgot$#', 'forgot'],
            ['GET|POST', '#^/reset$#', 'reset'],
            ['GET', '#^/language/(ru|en|lv|lt)$#', 'lang'],
            ['GET|POST', '#^/invitations/([a-f0-9]{64})$#', 'inboxInvitation'],
            ['POST', '#^/invitations/([a-f0-9]{64})/decline$#', 'declineInvitation'],
            ['GET|POST', '#^/join/([a-f0-9]{24})$#', 'join'],
            ['GET|POST', '#^/new$#', 'createGroup'],
            ['GET|POST', '#^/profile$#', 'profile'],
            ['GET', '#^/contact$#', 'contact'],
            ['GET', '#^/about$#', 'about'],
            ['GET', '#^/history$#', 'history'],
            ['POST', '#^/release/seen$#', 'releaseSeen'],
            ['POST', '#^/contact/send$#', 'contactSend'],
            ['POST', '#^/contact/answer$#', 'contactAnswer'],
            ['GET', '#^/g/(\d+)$#', 'group'],
            ['POST', '#^/g/(\d+)/wish$#', 'wish'],
            ['POST', '#^/g/(\d+)/bought$#', 'bought'],
            ['POST', '#^/g/(\d+)/ask$#', 'ask'],
            ['POST', '#^/g/(\d+)/answer$#', 'answer'],
            ['POST', '#^/g/(\d+)/draw$#', 'draw'],
            ['POST', '#^/g/(\d+)/redraw$#', 'redraw'],
            ['POST', '#^/g/(\d+)/remove$#', 'remove'],
            ['POST', '#^/g/(\d+)/remind$#', 'remind'],
            ['POST', '#^/g/(\d+)/registration$#', 'registration'],
            ['POST', '#^/g/(\d+)/invite/rotate$#', 'rotateInvite'],
            ['GET|POST', '#^/g/(\d+)/add$#', 'addMember'],
            ['GET|POST', '#^/g/(\d+)/member/(\d+)$#', 'editMember'],
            ['POST', '#^/g/(\d+)/member/(\d+)/block$#', 'blockMember'],
            ['POST', '#^/g/(\d+)/member/(\d+)/unlock$#', 'unlockMember'],
            ['GET|POST', '#^/admin/password-reset$#', 'adminReset'],
            ['POST', '#^/g/(\d+)/member/(\d+)/reveal$#', 'revealMember'],
            ['POST', '#^/g/(\d+)/delete$#', 'deleteGroup'],
            ['GET|POST', '#^/g/(\d+)/settings$#', 'groupSettings'],
            ['GET', '#^/([A-Za-z0-9]{24,128})$#', 'organizerLink'],
        ];
        foreach ($routes as [$methods, $re, $handler]) {
            if (preg_match($re, $path, $m) && in_array($method, explode('|', $methods), true)) {
                $this->$handler(...array_slice($m, 1));

                return;
            }
        }
        http_response_code(404);
        $this->render('message.twig', ['title' => 'notfound.title', 'text' => 'notfound.text']);
    }

    // helpers

    private function render(string $template, array $vars = []): void
    {
        $_SESSION['csrf'] ??= bin2hex(random_bytes(16));
        $flash = null;
        if (!isset($_SESSION['flash']['to']) || $_SESSION['flash']['to'] === ($_SERVER['REQUEST_URI'] ?? '/')) {
            $flash = $_SESSION['flash'] ?? null;
            unset($_SESSION['flash']);
        }
        $groupId = $vars['group']['id'] ?? $this->currentGroupId();
        echo $this->twig->render($template, $vars + [
            'lang' => $this->lang,
            'user' => $this->user,
            'csrf' => $_SESSION['csrf'],
            'flash' => $flash,
            'path' => parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH),
            'uri' => self::localPath($_SERVER['REQUEST_URI'] ?? '/'), // with the query: closing the release notice returns here
            'groupHome' => $groupId ? '/g/' . $groupId : null,
            'contactPath' => $groupId ? '/contact?group=' . $groupId : '/contact',
            'contactUnanswered' => $this->user !== null && $groupId ? $this->repo->unansweredForOwner((int) $this->user['id'], $groupId) : 0,
            // logged-out pages stay anonymous: no release notice there
            'releaseNotice' => $this->user !== null ? Releases::unseen($this->user['seen_release'] ?? null) : [],
        ]);
    }

    /** Only same-site paths: "/x" yes, "//host", "/\\host" or anything else becomes "/". */
    private static function localPath(mixed $to): string
    {
        return is_string($to) && preg_match('#^/(?![/\\\\])[^\\\\\x00-\x1F\x7F]*$#', $to) ? $to : '/';
    }

    private function redirect(string $to): never
    {
        $to = self::localPath($to);
        // Keep feedback about a group's draw or reminders on its destination, even with multiple tabs.
        if (isset($_SESSION['flash']) && (!isset($_SESSION['flash']['to']) || $_SESSION['flash']['to'] === ($_SERVER['REQUEST_URI'] ?? '/'))) {
            $_SESSION['flash']['to'] = explode('#', $to, 2)[0];
        }
        header('Location: ' . $to, true, 303);
        exit;
    }

    private function flash(string $key, string $kind = 'error'): void
    {
        $_SESSION['flash'] = ['kind' => $kind, 'key' => $key];
    }

    private function requireUser(): array
    {
        if ($this->user === null) {
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
                $_SESSION['after_login'] = self::localPath($_SERVER['REQUEST_URI'] ?? '/');
            }
            $this->redirect('/login');
        }

        return $this->user;
    }

    private function authInvite(): string
    {
        $token = (string) ($_GET['invite'] ?? $_SESSION['invite'] ?? '');
        if ($token !== '' && !preg_match('/^[a-f0-9]{24}$/D', $token)) {
            $this->invalidInvite();
            exit;
        }
        if ($token !== '') {
            unset($_SESSION['organizer'], $_SESSION['after_login']);
            $_SESSION['invite'] = $token;
        }
        return $token;
    }

    private function login(): void
    {
        $token = $this->authInvite();
        if ($this->user !== null) {
            $this->redirect($token === '' ? '/' : '/join/' . $token);
        }
        $email = trim((string) ($_POST['login'] ?? ''));
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            $u = $this->repo->userByLoginOrEmail($email);
            if ($u === null) {
                // same work for unknown logins, so timing does not tell which logins exist
                password_verify((string) ($_POST['password'] ?? ''), '$2y$12$Bq0KYG4z25eDG4qJKLJrjeOs/MhLKeCoV2KHRX02zdQgIKgte6Y/m');
            }
            if ($u !== null && $this->repo->isLoginLocked($u)) {
                usleep(300000);
                $this->flash('error.login_locked');
            } elseif ($u !== null && password_verify((string) ($_POST['password'] ?? ''), $u['password_hash'])) {
                $this->repo->clearFailedLogins((int) $u['id']);
                $this->signIn($u);
            } else {
                usleep(300000);
                if ($u !== null && $this->repo->recordFailedLogin((int) $u['id'])) {
                    foreach ($this->repo->membershipsForLoginEvent((int) $u['id']) as $membership) {
                        $this->repo->event((int) $membership['group_id'], 'login_locked', $membership['display_name']);
                    }
                    $this->flash('error.login_locked');
                } else {
                    $this->flash('error.login');
                }
            }
        }
        $this->inviteLoginForm($token, $email);
    }

    private function inviteLoginForm(string $token, string $login = '', bool $existingAccount = false): void
    {
        $group = $token === '' ? null : $this->repo->groupByInvite($token);
        $canRegister = Repo::inviteOpen($group, null);
        $this->render('login.twig', [
            'email' => $login === '' ? ($group['recipient_email'] ?? '') : $login, 'invite' => $token, 'canRegister' => $canRegister, 'existingAccount' => $existingAccount,
            'inviteGroup' => $group !== null && $group['drawn_at'] === null && ($group['personal'] || $group['registration_open']) ? $group : null,
        ]);
    }

    /** The organiser link allows registration without joining someone else's group. */
    private function organizerLink(string $token): void
    {
        $secret = $this->config->organizerToken();
        if ($secret === '' || !hash_equals($secret, $token)) {
            http_response_code(404);
            $this->render('message.twig', ['title' => 'notfound.title', 'text' => 'notfound.text']);

            return;
        }
        unset($_SESSION['invite']);
        if ($this->user !== null) {
            $this->repo->setOrganizer((int) $this->user['id']);
            $this->redirect('/new');
        }
        $_SESSION['organizer'] = hash('sha256', $secret);
        $_SESSION['after_login'] = '/new';
        $this->redirect('/register');
    }

    /** A short fingerprint of the password hash: a new password ends every other session. */
    private static function passwordMark(array $user): string
    {
        return substr(hash('sha256', (string) $user['password_hash']), 0, 16);
    }

    private function signIn(array $u): never
    {
        session_regenerate_id(true);
        $_SESSION['uid'] = (int) $u['id'];
        $_SESSION['login'] = (string) $u['login'];
        $_SESSION['pw'] = self::passwordMark($u);
        if ($this->hasOrganizerInvite()) {
            $this->repo->setOrganizer((int) $u['id']);
        }
        unset($_SESSION['organizer']);
        if (isset($_COOKIE['lang']) && in_array($_COOKIE['lang'], I18n::LANGS, true)) {
            $this->repo->setLang((int) $u['id'], $_COOKIE['lang']);
        }
        $to = isset($_SESSION['invite']) ? '/join/' . $_SESSION['invite'] : ($_SESSION['after_login'] ?? '/');
        unset($_SESSION['after_login'], $_SESSION['invite']);
        $this->redirect($to);
    }

    private function hasOrganizerInvite(): bool
    {
        $secret = $this->config->organizerToken();

        return $secret !== '' && hash_equals(hash('sha256', $secret), (string) ($_SESSION['organizer'] ?? ''));
    }

    private function register(): void
    {
        $token = $this->authInvite();
        if ($this->user !== null) {
            $this->redirect($token === '' ? '/' : '/join/' . $token);
        }
        $invite = $token === '' ? null : $this->repo->groupByInvite($token);
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !hash_equals($token, (string) ($_POST['invite_token'] ?? ''))) {
            $this->invalidInvite();
            return;
        }
        if ($token !== '' && !Repo::inviteOpen($invite, null)) {
            if ($invite !== null && $invite['invited_user'] !== null && Repo::inviteOpen($invite, (int) $invite['invited_user'])) {
                $this->redirect('/join/' . $token);
            }
            $this->invalidInvite();
            return;
        }
        if ($token === '' && !$this->hasOrganizerInvite()) {
            $this->redirect('/');
        }
        $form = ['login' => trim((string) ($_POST['login'] ?? '')), 'email' => trim((string) ($_POST['email'] ?? '')), 'name' => trim((string) ($_POST['name'] ?? ''))];
        $errors = [];
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            $password = (string) ($_POST['password'] ?? '');
            if ($error = $this->loginError($form['login'])) {
                $errors['login'] = $error;
            }
            if ($error = $this->emailError($form['email'], null)) {
                $errors['email'] = $error;
            }
            if ($invite !== null) {
                if (($errors['email'] ?? '') === 'error.email_taken') {
                    $this->inviteLoginForm($token, $form['email'], true);
                    return;
                }
                if ($form['email'] === '' && ($errors['login'] ?? '') === 'error.login_taken') {
                    $this->inviteLoginForm($token, $form['login'], true);
                    return;
                }
            }
            if (mb_strlen($form['name']) < 2 || mb_strlen($form['name']) > 40) {
                $errors['name'] = 'error.name';
            }
            if (strlen($password) < 8) {
                $errors['password'] = 'error.password';
            } elseif (!hash_equals($password, (string) ($_POST['password2'] ?? ''))) {
                $errors['password2'] = 'error.password_mismatch';
            }
            if (!$errors) {
                $id = $token !== '' ? $this->repo->registerWithInvite($token, $form, $password, $this->lang)
                    : $this->repo->createUser($form['login'], $form['email'] === '' ? null : $form['email'], $password, $form['name'], $this->lang);
                if ($id === null) {
                    if ($this->repo->userByEmail($form['email']) !== null) {
                        $this->inviteLoginForm($token, $form['email'], true);
                        return;
                    }
                    if ($this->repo->userByLogin($form['login']) !== null) {
                        $this->render('register.twig', ['form' => $form, 'errors' => ['login' => 'error.login_taken'], 'inviteGroup' => $invite, 'inviteToken' => $token]);
                        return;
                    }
                    $this->invalidInvite();
                    return;
                }
                $user = $this->repo->userById($id);
                $this->mail($user, 'mail.welcome.subject', 'mail.welcome.body', ['name' => $form['name'], 'login' => $form['login'], 'link' => $this->config->baseUrl() . '/']);
                $this->signIn($user);
            }
        }
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && $invite !== null) {
            $form['email'] = $invite['recipient_email'] ?? '';
        }
        $this->render('register.twig', ['form' => $form, 'errors' => $errors, 'inviteGroup' => $invite, 'inviteToken' => $token]);
    }

    private function logout(): void
    {
        $invite = (string) ($_POST['invite'] ?? '');
        $_SESSION = [];
        session_regenerate_id(true);
        $this->redirect(preg_match('/^[a-f0-9]{24}$/D', $invite) ? '/join/' . $invite : '/');
    }

    private function forgot(): void
    {
        $sent = false;
        $pending = null;
        $inviteToken = $this->authInvite();
        if ($inviteToken !== '') {
            $invite = $this->repo->groupByInvite($inviteToken);
            if ($invite !== null && $invite['invited_user'] !== null && Repo::inviteOpen($invite, (int) $invite['invited_user'])) {
                $recipient = $this->repo->userById((int) $invite['invited_user']);
                $pending = $recipient['pending'] ? $recipient : null;
            }
        }
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            $value = trim((string) ($_POST['login'] ?? ''));
            $u = $pending === null ? $this->repo->userByLoginOrEmail($value)
                : (strcasecmp((string) $pending['email'], $value) === 0 ? $pending : null);
            $token = empty($u['email']) ? null : $this->repo->createEmailReset((int) $u['id'], $u['email']);
            if ($token !== null) {
                $link = $this->config->baseUrl() . '/reset?token=' . $token;
                $this->mail($u, 'mail.reset.subject', 'mail.reset.body', ['link' => $link]);
            }
            $sent = true; // same answer either way: no account probing
        }
        $this->render('forgot.twig', ['sent' => $sent, 'activate' => $pending !== null, 'invite' => $inviteToken]);
    }

    private function reset(): void
    {
        $token = (string) ($_GET['token'] ?? $_POST['token'] ?? '');
        $u = $token !== '' ? $this->repo->userByReset($token) : null;
        if ($u === null) {
            $this->render('message.twig', ['title' => 'reset.invalid_title', 'text' => 'reset.invalid_text']);

            return;
        }
        $error = null;
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            $password = (string) ($_POST['password'] ?? '');
            $login = trim((string) ($_POST['login'] ?? ''));
            if ($u['pending'] && ($loginError = $this->loginError($login))) {
                $error = $loginError;
            } elseif (strlen($password) < 8) {
                $error = 'error.password';
            } elseif (!hash_equals($password, (string) ($_POST['password2'] ?? ''))) {
                $error = 'error.password_mismatch';
            } else {
                $updated = $this->repo->resetPassword($token, $password, $login);
                if ($updated === null) {
                    $this->render('message.twig', ['title' => 'reset.invalid_title', 'text' => 'reset.invalid_text']);

                    return;
                }
                $this->flash('reset.done', 'ok');
                $this->signIn($updated);
            }
        }
        $this->render('reset.twig', ['token' => $token, 'error' => $error, 'pending' => (bool) $u['pending'], 'email' => $u['email'], 'login' => trim((string) ($_POST['login'] ?? ''))]);
    }

    private function about(): void
    {
        $this->requireUser();
        $this->render('about.twig', ['version' => Releases::current()]);
    }

    private function history(): void
    {
        $this->requireUser();
        $this->render('history.twig', ['releases' => Releases::ALL]);
    }

    /** The release popup was closed: never show it again to this account, on any device. */
    private function releaseSeen(): void
    {
        $user = $this->requireUser();
        $this->repo->markReleaseSeen((int) $user['id']);
        $this->redirect(self::localPath($_POST['back'] ?? '/'));
    }

    private function lang(string $lang): void
    {
        setcookie('lang', $lang, ['expires' => time() + 60 * 60 * 24 * 365, 'path' => '/', 'samesite' => 'Lax', 'httponly' => true]);
        if ($this->user !== null) {
            $this->repo->setLang((int) $this->user['id'], $lang);
        }
        $this->redirect(self::localPath($_GET['back'] ?? '/'));
    }

    private function currentGroupId(): ?int
    {
        return $this->user === null ? null
            : $this->repo->currentGroupId((int) $this->user['id'], (int) ($_SESSION['active_group'] ?? 0));
    }

    private function home(): void
    {
        if ($this->user === null) {
            $this->render('login.twig', ['email' => '', 'invite' => null]);

            return;
        }
        $groupId = $this->currentGroupId();
        if ($groupId !== null) {
            $this->redirect('/g/' . $groupId);
        }
        unset($_SESSION['active_group']);
        $this->redirect('/groups');
    }

    private function groups(): void
    {
        $user = $this->requireUser();
        $this->render('home.twig', [
            'invitations' => $this->repo->pendingInvitations((int) $user['id']),
            'groups' => $this->repo->groupsOf((int) $user['id']),
            'overview' => $user['super_admin'] ? $this->repo->groupSummaries((int) $user['id']) : [],
        ]);
    }

    private function contact(): void
    {
        $user = $this->requireUser();
        $uid = (int) $user['id'];
        $id = (int) ($_GET['group'] ?? 0);
        if (!$id) {
            $groups = $this->repo->groupsOf($uid);
            if (count($groups) === 1) {
                $this->redirect('/contact?group=' . $groups[0]['id']);
            }
            $this->render('contact.twig', ['choices' => $groups]);
            return;
        }
        [$group] = $this->loadGroup((string) $id);
        $owner = $this->isOwner($group);
        $this->render('contact.twig', [
            'group' => $group,
            'topics' => Repo::CONTACT_TOPICS,
            'mine' => $this->repo->contactsBy($uid, $id),
            'inbox' => $owner ? $this->repo->contactsForOwner($uid, $id) : [],
            'isAdmin' => $owner,
        ]);
    }

    private function contactSend(): void
    {
        $user = $this->requireUser();
        $uid = (int) $user['id'];
        $gid = (int) ($_POST['group'] ?? 0);
        $topic = (string) ($_POST['topic'] ?? '');
        $text = mb_substr(trim((string) ($_POST['message'] ?? '')), 0, 2000);
        $group = $this->repo->group($gid);
        $me = $group ? $this->repo->member($gid, $uid) : null;
        if ($group === null || $me === null || $me['blocked'] || (int) $group['owner_id'] === $uid
            || !in_array($topic, Repo::CONTACT_TOPICS, true) || $text === '') {
            $this->flash('contact.invalid');
            $this->redirect('/contact?group=' . $gid);
        }
        if (!$this->repo->sendContact($gid, $uid, $topic, $text)) {
            $this->redirect('/groups');
        }
        $this->repo->recordGroupVisit($gid, $uid);
        $owner = $this->repo->userById((int) $group['owner_id']);
        if ($owner !== null) {
            $lang = $owner['lang'] ?: 'ru';
            $this->mail($owner, 'mail.contact.subject', 'mail.contact.body', [
                'group' => $group['name'], 'name' => $me['display_name'],
                'topic' => I18n::t($lang, 'contact.topic.' . $topic), 'link' => $this->config->baseUrl() . '/contact?group=' . $gid,
            ]);
        }
        $this->flash('contact.sent', 'ok');
        $this->redirect('/contact?group=' . $gid);
    }

    private function contactAnswer(): void
    {
        $user = $this->requireUser();
        $gid = (int) ($_POST['group'] ?? 0);
        [$group] = $this->loadGroup((string) $gid, ownerOnly: true);
        $text = mb_substr(trim((string) ($_POST['answer'] ?? '')), 0, 2000);
        $author = $text === '' ? null : $this->repo->answerContact((int) ($_POST['message'] ?? 0), (int) $user['id'], $gid, $text);
        if ($author !== null) {
            $this->mail($author, 'mail.contact_answer.subject', 'mail.contact_answer.body', ['link' => $this->config->baseUrl() . '/contact?group=' . $gid]);
            $this->flash('contact.answered', 'ok');
        }
        $this->redirect('/contact?group=' . $gid);
    }

    private function createGroup(): void
    {
        $user = $this->requireUser();
        [$form, $errors, $values] = $this->groupForm(['name' => '', 'budget_recommended' => '', 'budget_max' => '', 'exchange_date' => '']);
        if ($values !== null) {
            $id = $this->repo->createGroup((int) $user['id'], $values['name'], $values['rec'], $values['max'], $values['date'], (string) $user['name']);
            $this->flash('group.created', 'ok');
            $this->redirect('/g/' . $id);
        }
        $this->render('new.twig', ['form' => $form, 'errors' => $errors, 'group' => null]);
    }

    /** Admin changes the group's name, budget and date. */
    private function groupSettings(string $id): void
    {
        [$group] = $this->loadGroup($id, ownerOnly: true);
        [$form, $errors, $values] = $this->groupForm([
            'name' => $group['name'],
            'budget_recommended' => (string) ($group['budget_recommended'] ?? ''),
            'budget_max' => (string) ($group['budget_max'] ?? ''),
            'exchange_date' => (string) ($group['exchange_date'] ?? ''),
        ]);
        if ($values !== null) {
            $this->repo->updateGroup((int) $group['id'], $values['name'], $values['rec'], $values['max'], $values['date']);
            $this->repo->event((int) $group['id'], 'settings_changed');
            $this->flash('settings.saved', 'ok');
            $this->redirect('/g/' . $group['id']);
        }
        $this->render('new.twig', ['form' => $form, 'errors' => $errors, 'group' => $group]);
    }

    /**
     * Shared group form: returns the form values to show, errors, and the clean values on a valid POST.
     *
     * @return array{0: array<string, string>, 1: array<string, string>, 2: ?array{name: string, rec: ?int, max: ?int, date: ?string}}
     */
    private function groupForm(array $defaults): array
    {
        $post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
        $form = [];
        foreach ($defaults as $key => $default) {
            $form[$key] = $post ? trim((string) ($_POST[$key] ?? '')) : $default;
        }
        if (!$post) {
            return [$form, [], null];
        }
        $errors = [];
        if (mb_strlen($form['name']) < 2 || mb_strlen($form['name']) > 60) {
            $errors['name'] = 'error.group_name';
        }
        $int = ['options' => ['min_range' => 1, 'max_range' => 100000]];
        $rec = $form['budget_recommended'] === '' ? null : filter_var($form['budget_recommended'], FILTER_VALIDATE_INT, $int);
        $max = $form['budget_max'] === '' ? null : filter_var($form['budget_max'], FILTER_VALIDATE_INT, $int);
        if ($rec === false || $max === false || ($rec !== null && $max !== null && $max < $rec)) {
            $errors['budget'] = 'error.budget';
        }
        $date = $form['exchange_date'] === '' ? null : $form['exchange_date'];
        $parsed = $date === null ? null : \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($date !== null && ($parsed === false || $parsed->format('Y-m-d') !== $date)) {
            $errors['exchange_date'] = 'error.date';
        }

        return [$form, $errors, $errors ? null : ['name' => $form['name'], 'rec' => $rec, 'max' => $max, 'date' => $date]];
    }

    private function inboxInvitation(string $reference): void
    {
        $this->requireUser();
        $this->join($reference, true);
    }

    private function declineInvitation(string $reference): void
    {
        $user = $this->requireUser();
        if ($this->repo->declineInvitation($reference, (int) $user['id'])) {
            $this->flash('invite.declined', 'ok');
        }
        $this->redirect('/groups');
    }

    private function join(string $token, bool $fromInbox = false): void
    {
        $group = $this->repo->groupByInvite($token, $fromInbox ? (int) $this->user['id'] : null);
        $path = ($fromInbox ? '/invitations/' : '/join/') . $token;
        $uid = $this->user === null ? null : (int) $this->user['id'];
        if ($group === null) {
            $this->invalidInvite();
            return;
        }
        if ($uid !== null && $group['invited_user'] !== null && $uid !== (int) $group['invited_user']) {
            $this->render('message.twig', ['title' => 'invite.switch_account', 'text' => 'invite.other_account', 'switchInvite' => $token]);
            return;
        }
        if ($uid !== null && $this->repo->member((int) $group['id'], $uid) !== null) {
            $this->redirect('/g/' . $group['id']);
        }
        if ($uid === null) {
            unset($_SESSION['organizer'], $_SESSION['after_login']);
            $_SESSION['invite'] = $token;
            if ($group['invited_user'] !== null && $group['drawn_at'] === null) {
                $recipient = $this->repo->userById((int) $group['invited_user']);
                if ($recipient['pending']) {
                    $this->redirect('/forgot?invite=' . $token);
                }
            }
            $this->inviteLoginForm($token);
            return;
        }
        if ($group['drawn_at'] !== null || (!$group['registration_open'] && !$group['personal'])) {
            $reason = $group['drawn_at'] !== null ? 'join.closed' : 'join.paused';
            $this->render('message.twig', ['title' => $reason . '_title', 'text' => $reason . '_text']);
            return;
        }
        $post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
        $name = $post ? trim((string) ($_POST['name'] ?? '')) : $this->user['name'];
        if (!$post || !self::validName($name)) {
            $this->render('join.twig', [
                'groupName' => $group['name'], 'organizerName' => $group['organizer_name'],
                'name' => $name, 'error' => $post, 'joinPath' => $path,
            ]);
            return;
        }
        if (!$this->repo->acceptInvite($token, $uid, $name, $fromInbox)) {
            $this->redirect($path);
        }
        $owner = $this->repo->userById((int) $group['owner_id']);
        if ($owner !== null && (int) $owner['id'] !== $uid) {
            $this->mail($owner, 'mail.joined.subject', 'mail.joined.body', ['name' => $name, 'group' => $group['name'], 'link' => $this->config->baseUrl() . '/g/' . $group['id']]);
        }
        $this->flash('join.done', 'ok');
        $this->redirect('/g/' . $group['id']);
    }

    private function invalidInvite(): void
    {
        http_response_code(404);
        $this->render('message.twig', ['title' => 'join.invalid_title', 'text' => 'join.invalid_text']);
    }

    private function rotateInvite(string $id): void
    {
        [$group] = $this->loadGroup($id, ownerOnly: true);
        if ($this->repo->rotateInvite((int) $id, (int) $this->user['id'], (string) ($_POST['previous'] ?? ''))) {
            $this->flash('invite.updated', 'ok');
        }
        $this->redirect('/g/' . $id . '#invitations');
    }

    /** @return array{0: array, 1: array} group and the current member, or 404 */
    private function loadGroup(string $id, bool $ownerOnly = false): array
    {
        $this->requireUser();
        $group = $this->repo->group((int) $id);
        $me = $group ? $this->repo->member((int) $group['id'], (int) $this->user['id']) : null;
        if ($group === null || $me === null || $me['blocked']) {
            if ((int) ($_SESSION['active_group'] ?? 0) === (int) $id) {
                unset($_SESSION['active_group']);
            }
            http_response_code(404);
            $this->render('message.twig', ['title' => 'notfound.title', 'text' => 'notfound.text']);
            exit;
        }

        if ($ownerOnly) {
            $this->requireOwner($group);
        }
        $this->repo->recordGroupVisit((int) $group['id'], (int) $me['user_id']);
        $_SESSION['active_group'] = (int) $group['id'];

        return [$group, $me];
    }

    private function isOwner(array $group): bool
    {
        return (int) $group['owner_id'] === (int) $this->user['id'];
    }

    private function requireOwner(array $group): void
    {
        if (!$this->isOwner($group)) {
            http_response_code(403);
            $this->render('message.twig', ['title' => 'notfound.title', 'text' => 'notfound.text']);
            exit;
        }
    }

    /** Members who take part: everyone not blocked by the admin. */
    private static function active(array $members): array
    {
        return array_values(array_filter($members, fn ($m) => !$m['blocked']));
    }

    private function canDraw(array $group, array $members): bool
    {
        $members = self::active($members);
        if ($group['drawn_at'] !== null || count($members) < Draw::MIN_MEMBERS) {
            return false;
        }
        foreach ($members as $m) {
            if (!$m['ready']) {
                return false;
            }
        }

        return true;
    }

    private function group(string $id): void
    {
        [$group, $me] = $this->loadGroup($id);
        $members = $this->repo->publicMembers((int) $group['id']);
        $owner = $this->isOwner($group);
        $this->render('group.twig', [
            'group' => $group,
            'me' => $me,
            'members' => $members,
            'lastVisits' => $owner ? $this->repo->lastVisitsForOwner((int) $id, (int) $me['user_id']) : [],
            'readyCount' => count(array_filter(self::active($members), fn ($m) => $m['ready'])),
            'activeCount' => count(self::active($members)),
            'isOwner' => $owner,
            'canDraw' => $this->canDraw($group, $members),
            'recipient' => $this->repo->recipientOf($me),
            'asked' => $me['recipient_member_id'] !== null ? $this->repo->questionsAskedBy((int) $me['id']) : [],
            'toMe' => $group['drawn_at'] !== null ? $this->repo->questionsFor((int) $me['id']) : [],
            'gifts' => $group['drawn_at'] !== null ? $this->repo->giftProgress((int) $group['id']) : null,
            'inviteUrl' => $this->config->baseUrl() . '/join/' . $group['invite_token'],
            'events' => $owner ? $this->repo->events((int) $group['id']) : [],
            'minMembers' => Draw::MIN_MEMBERS,
        ]);
    }

    private function groupName(string $id): void
    {
        [$group, $me] = $this->loadGroup($id);
        $name = trim((string) ($_POST['name'] ?? ''));
        if (self::validName($name)) {
            $this->repo->renameMember((int) $me['id'], $name);
            $this->flash('member.saved', 'ok');
        } else {
            $this->flash('error.name');
        }
        $this->redirect('/g/' . $group['id']);
    }

    private function wish(string $id): void
    {
        [$group, $me] = $this->loadGroup($id);
        $wish = mb_substr(trim((string) ($_POST['wish'] ?? '')), 0, 1000);
        $surprise = isset($_POST['surprise']);
        if ($wish === '' && !$surprise) {
            $this->flash('error.wish');
            $this->redirect('/g/' . $group['id']);
        }
        $changed = $wish !== $me['wish'] || $surprise !== (bool) $me['surprise'];
        $this->repo->saveWish((int) $me['id'], $wish, $surprise);
        if ($changed) {
            $this->repo->event((int) $group['id'], $me['ready'] ? 'wish_changed' : 'ready', $me['display_name']);
        }
        $gid = (int) $group['id'];
        $link = $this->config->baseUrl() . '/g/' . $gid;
        if ($group['drawn_at'] !== null && $changed) {
            $giver = $this->repo->giverOf((int) $me['id']);
            if ($giver !== null) {
                $this->mail($giver, 'mail.wish_changed.subject', 'mail.wish_changed.body', ['group' => $group['name'], 'link' => $link]);
            }
        } elseif (!$me['ready'] && $this->canDraw($group, $this->repo->publicMembers($gid))) {
            $owner = $this->repo->userById((int) $group['owner_id']);
            $this->mail($owner, 'mail.all_ready.subject', 'mail.all_ready.body', ['group' => $group['name'], 'link' => $link]);
        }
        $this->flash('wish.saved', 'ok');
        $this->redirect('/g/' . $gid);
    }

    private function bought(string $id): void
    {
        [$group, $me] = $this->loadGroup($id);
        if ($group['drawn_at'] === null) {
            $this->redirect('/g/' . $group['id']);
        }
        $bought = !$me['gift_bought'];
        $this->repo->setGiftBought((int) $me['id'], $bought);
        if ($bought) {
            $this->repo->event((int) $group['id'], 'bought', $me['display_name']);
        }
        $this->flash($bought ? 'bought.done' : 'bought.undone', 'ok');
        $this->redirect('/g/' . $group['id']);
    }

    /** The giver asks their recipient a question; the recipient never learns who asked. */
    private function ask(string $id): void
    {
        [$group, $me] = $this->loadGroup($id);
        $text = mb_substr(trim((string) ($_POST['question'] ?? '')), 0, 500);
        if ($group['drawn_at'] === null || $me['recipient_member_id'] === null || $text === '') {
            $this->redirect('/g/' . $group['id']);
        }
        if (!$this->repo->askQuestion((int) $group['id'], (int) $me['id'], (int) $me['recipient_member_id'], $text)) {
            $this->redirect('/g/' . $group['id']);
        }
        $to = $this->repo->memberWithUser((int) $group['id'], (int) $me['recipient_member_id']);
        if ($to !== null) {
            $this->mail($to, 'mail.question.subject', 'mail.question.body', ['group' => $group['name'], 'link' => $this->config->baseUrl() . '/g/' . $group['id']]);
        }
        $this->flash('ask.done', 'ok');
        $this->redirect('/g/' . $group['id']);
    }

    private function answer(string $id): void
    {
        [$group, $me] = $this->loadGroup($id);
        $text = mb_substr(trim((string) ($_POST['answer'] ?? '')), 0, 500);
        $giverId = $text === '' ? null : $this->repo->answerQuestion((int) ($_POST['question'] ?? 0), (int) $me['id'], $text);
        if ($giverId !== null) {
            $giver = $this->repo->memberWithUser((int) $group['id'], $giverId);
            if ($giver !== null) {
                $this->mail($giver, 'mail.answer.subject', 'mail.answer.body', ['group' => $group['name'], 'link' => $this->config->baseUrl() . '/g/' . $group['id']]);
            }
            $this->flash('answer.done', 'ok');
        }
        $this->redirect('/g/' . $group['id']);
    }

    private function draw(string $id): void
    {
        [$group] = $this->loadGroup($id, ownerOnly: true);
        $gid = (int) $group['id'];
        $members = $this->repo->publicMembers($gid);
        if (!$this->canDraw($group, $members)) {
            $this->flash('error.cannot_draw');
            $this->redirect('/g/' . $gid);
        }
        if (!$this->confirmed()) {
            $this->confirmPage($group, 'draw', 'draw.confirm_title', 'draw.confirm_text', [], ['n' => count(self::active($members))], true);
        }
        if (!$this->repo->saveDraw($gid, Draw::assign(array_map(fn ($m) => (int) $m['id'], self::active($members))))) {
            $this->flash('error.cannot_draw');
            $this->redirect('/g/' . $gid);
        }
        $this->repo->event($gid, 'drawn');
        $members = self::active($this->repo->membersWithEmail($gid));
        $sent = 0;
        foreach ($members as $m) {
            $sent += $this->mail($m, 'mail.drawn.subject', 'mail.drawn.body', ['group' => $group['name'], 'link' => $this->config->baseUrl() . '/g/' . $gid]) ? 1 : 0;
        }
        $_SESSION['flash'] = ['kind' => 'ok', 'key' => 'draw.done', 'params' => ['n' => $sent, 'total' => count($members)]];
        $this->redirect('/g/' . $gid);
    }

    private function confirmed(): bool
    {
        return ($_POST['confirm'] ?? '') === 'yes';
    }

    /** $safe: the action removes nothing (draw, reminder, block), so the button is not rose. */
    private function confirmPage(array $group, string $action, string $title, string $text, array $hidden = [], array $params = [], bool $safe = false): never
    {
        $this->render('confirm.twig', ['group' => $group, 'action' => $action, 'title' => $title, 'text' => $text, 'hidden' => $hidden,
            'params' => $params + ['name' => $hidden['name'] ?? ''], 'safe' => $safe]);
        exit;
    }

    private function redraw(string $id): void
    {
        [$group] = $this->loadGroup($id, ownerOnly: true);
        if ($group['drawn_at'] === null) {
            $this->redirect('/g/' . $group['id']);
        }
        if (!$this->confirmed()) {
            $this->confirmPage($group, 'redraw', 'redraw.title', 'redraw.text');
        }
        $this->repo->resetDraw((int) $group['id']);
        $this->repo->event((int) $group['id'], 'draw_reset');
        $this->flash('redraw.done', 'ok');
        $this->redirect('/g/' . $group['id']);
    }

    private function remove(string $id): void
    {
        [$group, $me] = $this->loadGroup($id, ownerOnly: true);
        $target = $this->repo->memberById((int) $group['id'], (int) ($_POST['member'] ?? 0));
        if ($target === null || $group['drawn_at'] !== null || (int) $target['id'] === (int) $me['id']) {
            $this->flash($group['drawn_at'] !== null ? 'error.remove_after_draw' : 'error.cannot_remove');
            $this->redirect('/g/' . $group['id']);
        }
        if (!$this->confirmed()) {
            $this->confirmPage($group, 'remove', 'remove.title', 'remove.text', ['member' => $target['id'], 'name' => $target['display_name']]);
        }
        $this->repo->removeMember((int) $group['id'], (int) $target['id']);
        $this->repo->event((int) $group['id'], 'removed', $target['display_name']);
        $this->flash('remove.done', 'ok');
        $this->redirect('/g/' . $group['id']);
    }

    private function remind(string $id): void
    {
        [$group] = $this->loadGroup($id, ownerOnly: true);
        $targets = array_filter($this->repo->membersWithEmail((int) $group['id']),
            fn ($m) => !$m['ready'] && !$m['blocked'] && !empty($m['email']) && $m['user_id'] !== $this->user['id']);
        if (!$this->confirmed()) {
            $this->confirmPage($group, 'remind', 'remind.confirm_title', 'remind.confirm_text', [], ['n' => count($targets)], true);
        }
        $n = 0;
        foreach ($targets as $m) {
            $n += $this->mail($m, 'mail.remind.subject', 'mail.remind.body', ['group' => $group['name'], 'link' => $this->config->baseUrl() . '/g/' . $group['id']]) ? 1 : 0;
        }
        $this->repo->event((int) $group['id'], 'reminded');
        $_SESSION['flash'] = ['kind' => 'ok', 'key' => 'remind.done', 'params' => ['n' => $n]];
        $this->redirect('/g/' . $group['id']);
    }

    private function registration(string $id): void
    {
        [$group] = $this->loadGroup($id, ownerOnly: true);
        $open = !$group['registration_open'];
        $this->repo->setRegistrationOpen((int) $group['id'], $open);
        $this->repo->event((int) $group['id'], $open ? 'registration_opened' : 'registration_closed');
        $this->flash($open ? 'registration.opened' : 'registration.closed', 'ok');
        $this->redirect('/g/' . $group['id']);
    }

    private static function validName(string $name): bool
    {
        return mb_strlen($name) >= 2 && mb_strlen($name) <= 40;
    }

    /** A free login: letters and digits only, 3–30 characters. */
    private function loginError(string $login): ?string
    {
        if (!preg_match(Repo::LOGIN_PATTERN, $login)) {
            return 'error.login_format';
        }

        return $this->repo->userByLogin($login) !== null ? 'error.login_taken' : null;
    }

    /** Email is optional; when given it must be valid and not used by another account. */
    private function emailError(string $email, ?int $ownUserId): ?string
    {
        if ($email === '') {
            return null;
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return 'error.email';
        }
        $other = $this->repo->userByEmail($email);

        return $other !== null && (int) $other['id'] !== $ownUserId ? 'error.email_taken' : null;
    }

    /** Own profile: name and email anytime (email needs the current password), password with the current one; never the login. */
    private function profile(): void
    {
        $user = $this->requireUser();
        $uid = (int) $user['id'];
        $form = ['name' => trim((string) ($_POST['name'] ?? $user['name'])), 'email' => trim((string) ($_POST['email'] ?? ($user['email'] ?? '')))];
        $errors = [];
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            $new = (string) ($_POST['new_password'] ?? '');
            $emailChanged = strcasecmp($form['email'], (string) ($user['email'] ?? '')) !== 0;
            if (!self::validName($form['name'])) {
                $errors['name'] = 'error.name';
            }
            if ($error = $this->emailError($form['email'], $uid)) {
                $errors['email'] = $error;
            }
            if ($new !== '' && strlen($new) < 8) {
                $errors['new_password'] = 'error.password';
            } elseif ($new !== '' && !hash_equals($new, (string) ($_POST['new_password2'] ?? ''))) {
                $errors['new_password'] = 'error.password_mismatch';
            }
            if (($emailChanged || $new !== '') && !password_verify((string) ($_POST['current_password'] ?? ''), $user['password_hash'])) {
                $errors['current_password'] = 'error.current_password';
            }
            if (!$errors) {
                $this->repo->updateProfile($uid, $form['name'], $form['email'] === '' ? null : $form['email']);
                if ($new !== '') {
                    $this->repo->setPassword($uid, $new);
                    $_SESSION['pw'] = self::passwordMark($this->repo->userById($uid)); // keep this session, end the others
                }
                $this->flash('profile.saved', 'ok');
                $this->redirect('/profile');
            }
        }
        $this->render('profile.twig', ['form' => $form, 'errors' => $errors]);
    }

    /** An individual invitation remains usable for seven days, including while the shared link is paused. */
    private function addMember(string $id): void
    {
        [$group, $me] = $this->loadGroup($id, ownerOnly: true);
        $gid = (int) $group['id'];
        if ($group['drawn_at'] !== null) {
            $this->flash('error.after_draw');
            $this->redirect('/g/' . $gid);
        }
        $form = ['email' => trim((string) ($_POST['email'] ?? ''))];
        $errors = [];
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            if (!filter_var($form['email'], FILTER_VALIDATE_EMAIL)) {
                $errors['email'] = 'error.email';
            } else {
                $existing = $this->repo->userByEmail($form['email']);
                if ($existing !== null && $this->repo->member($gid, (int) $existing['id']) !== null) {
                    $this->flash('invite.email_sent', 'ok');
                    $this->redirect('/g/' . $gid);
                }
                $token = $this->repo->personalInvite($gid, $form['email']);
                $url = $this->config->baseUrl() . '/join/' . $token;
                $recipient = $existing ?? ['email' => $form['email'], 'lang' => $this->lang];
                $sent = $this->mail($recipient, 'mail.invited.subject', 'mail.group_invite.body',
                    ['group' => $group['name'], 'owner' => $me['display_name'], 'link' => $url]);
                $this->flash($sent ? 'invite.email_sent' : 'add.done_no_mail', $sent ? 'ok' : 'error');
                $this->redirect('/g/' . $gid);
            }
        }
        $this->render('member.twig', ['group' => $group, 'form' => $form, 'errors' => $errors, 'member' => null]);
    }

    private function deleteGroup(string $id): void
    {
        [$group] = $this->loadGroup($id, ownerOnly: true);
        if (!$this->confirmed()) {
            $this->confirmPage($group, 'delete', 'delete_group.title', 'delete_group.text', ['name' => $group['name']]);
        }
        $this->repo->deleteGroup((int) $group['id']);
        unset($_SESSION['active_group']);
        $this->flash('delete_group.done', 'ok');
        $this->redirect('/groups');
    }

    /**
     * Admin looks at one member's wish and both pairs (gives to / gets from). Only by POST with CSRF and
     * the explicit "yes" from the small confirmation; never for the admin's own card.
     */
    private function revealMember(string $id, string $memberId): void
    {
        [$group, $me] = $this->loadGroup($id, ownerOnly: true);
        $gid = (int) $group['id'];
        $owner = (int) $this->user['id'];
        $member = $this->repo->memberForEdit($gid, (int) $memberId, $owner);
        $full = $this->repo->memberById($gid, (int) $memberId);
        $what = (string) ($_POST['what'] ?? '');
        if ($member === null || $full === null || (int) $full['id'] === (int) $me['id'] || !$this->confirmed()
            || !in_array($what, ['wish', 'gives', 'gets'], true)) {
            $this->redirect('/g/' . $gid . '/member/' . (int) $memberId);
        }
        // one piece at a time: the wish, or who they give to, or who gives to them
        $revealed = ['what' => $what];
        if ($what === 'wish') {
            $revealed += ['wish' => $full['wish'], 'surprise' => (bool) $full['surprise']];
        } elseif ($what === 'gives') {
            $to = $this->repo->recipientOf($full);
            $revealed['name'] = $to !== null ? $to['display_name'] : null;
        } else {
            $giver = $this->repo->giverOf((int) $full['id']);
            $revealed['name'] = $giver !== null ? $giver['display_name'] : null;
        }
        $this->render('member.twig', [
            'group' => $group,
            'form' => ['name' => $member['display_name']],
            'errors' => [],
            'member' => $member,
            'isSelf' => false,
            'revealed' => $revealed,
        ]);
    }

    /** Admin lifts a login lock (5 wrong passwords) of a member of this group. */
    private function unlockMember(string $id, string $memberId): void
    {
        [$group] = $this->loadGroup($id, ownerOnly: true);
        $target = $this->repo->memberById((int) $group['id'], (int) $memberId);
        if ($target !== null && $this->repo->unlockForOwner((int) $target['user_id'], (int) $this->user['id'])) {
            $this->repo->event((int) $group['id'], 'login_unlocked', $target['display_name']);
            $this->flash('unlock_login.done', 'ok');
        }
        $this->redirect('/g/' . $group['id'] . '/member/' . (int) $memberId);
    }

    private function adminReset(): void
    {
        $issuer = $this->requireUser();
        if (!$issuer['super_admin']) {
            http_response_code(403);
            $this->render('message.twig', ['title' => 'notfound.title', 'text' => 'notfound.text']);
            return;
        }
        $login = trim((string) ($_POST['login'] ?? ''));
        $result = null;
        $link = null;
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            $target = $this->repo->issueAdminReset((int) $issuer['id'], $login);
            if ($target === null) {
                $result = 'admin_reset.unavailable';
            } else {
                $url = $this->config->baseUrl() . '/reset?token=' . $target['token'];
                if (empty($target['email'])) {
                    $link = $url;
                } else {
                    $sent = $this->mail($target, 'mail.reset.subject', 'mail.reset.body', ['link' => $url]);
                    $result = $sent ? 'admin_reset.sent' : 'admin_reset.failed';
                }
            }
        }
        $this->render('admin-reset.twig', ['login' => $login, 'result' => $result, 'link' => $link]);
    }

    private function blockMember(string $id, string $memberId): void
    {
        [$group, $me] = $this->loadGroup($id, ownerOnly: true);
        $target = $this->repo->memberById((int) $group['id'], (int) $memberId);
        if ($target === null || (int) $target['id'] === (int) $me['id']) {
            $this->redirect('/g/' . $group['id']);
        }
        $block = !$target['blocked'];
        // after the draw a block leaves a hole in the circle: say so and ask first
        if ($block && $group['drawn_at'] !== null && !$this->confirmed()) {
            $this->confirmPage($group, 'member/' . (int) $target['id'] . '/block', 'block.confirm_title', 'block.confirm_text', ['name' => $target['display_name']], [], true);
        }
        $this->repo->setBlocked((int) $target['id'], $block);
        $this->repo->event((int) $group['id'], $block ? 'blocked' : 'unblocked', $target['display_name']);
        $this->flash($block ? 'block.done' : 'unblock.done', 'ok');
        $this->redirect('/g/' . $group['id'] . '/member/' . $target['id']);
    }

    /** The owner may edit only the group-local name. */
    private function editMember(string $id, string $memberId): void
    {
        [$group, $me] = $this->loadGroup($id, ownerOnly: true);
        $gid = (int) $group['id'];
        $owner = (int) $this->user['id'];
        $member = $this->repo->memberForEdit($gid, (int) $memberId, $owner);
        if ($member === null) {
            $this->redirect('/g/' . $gid);
        }
        $form = ['name' => trim((string) ($_POST['name'] ?? $member['display_name']))];
        $errors = [];
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            if (!self::validName($form['name'])) {
                $errors['name'] = 'error.name';
            }
            if (!$errors) {
                if ($form['name'] !== $member['display_name']) {
                    $this->repo->renameMember((int) $member['id'], $form['name']);
                    $this->repo->event($gid, 'renamed', $member['display_name'] . ' → ' . $form['name']);
                }
                $this->flash('member.saved', 'ok');
                $this->redirect('/g/' . $gid);
            }
        }
        $this->render('member.twig', ['group' => $group, 'form' => $form, 'errors' => $errors, 'member' => $member, 'isSelf' => (int) $member['user_id'] === $owner]);
    }

    /** Mail in the recipient's language. Letters never name a recipient of the draw. */
    private function mail(array $to, string $subjectKey, string $bodyKey, array $params): bool
    {
        if (empty($to['email'])) {
            return false; // no email: this member follows everything on the site
        }
        $lang = $to['lang'] ?? 'ru';

        return $this->mailer->send((string) $to['email'], I18n::t($lang, $subjectKey, $params), I18n::t($lang, $bodyKey, $params) . "\n\n— Secret Santa · " . $this->config->baseUrl());
    }
}
