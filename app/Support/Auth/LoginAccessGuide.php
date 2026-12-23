<?php

namespace App\Support\Auth;

/**
 * The "Show me how" balloons of a Login access page - Staff and Parents
 * share the page (livewire/partials/login-access/*), so they share the words,
 * with the few places where a parent's login and a staff login differ.
 *
 * One guide per state of the page: no login yet, and each tab once there is
 * one (id(): <audience>-login-<state>). The remove-login dialog has its own.
 * Each balloon names a real thing on the page (`data-guide`); one that is not
 * on screen - Unblock on a login that is not blocked, Back to role with no
 * change made - is skipped.
 */
final class LoginAccessGuide
{
    /** @param  'parent'|'staff'  $audience */
    public function __construct(private readonly string $audience) {}

    public function id(string $tab, bool $hasLogin): string
    {
        return $this->audience.'-login-'.($hasLogin ? $tab : 'none');
    }

    public function removeId(): string
    {
        return $this->audience.'-login-remove';
    }

    /** @return list<array{target?: string, title: string, body: string}> */
    public function steps(string $tab, bool $hasLogin, bool $isSelf = false): array
    {
        if (! $hasLogin) {
            return $this->none();
        }

        return match ($tab) {
            'pages' => $this->pages(),
            'sessions' => $this->sessions(),
            default => $this->signIn($isSelf),
        };
    }

    /** @return list<array{target?: string, title: string, body: string}> */
    private function none(): array
    {
        $parent = $this->audience === 'parent';

        return array_values(array_filter([
            $parent
                ? ['target' => '[data-guide="parents"]', 'title' => __('Pick a parent'), 'body' => __('The father and the mother each get their own login. Tap a parent to see theirs. "No login" means they cannot sign in yet.')]
                : ['target' => '[data-guide="person"]', 'title' => __('Whose login'), 'body' => __('The member of staff this page is about. "No login yet" means they cannot sign in.')],
            $parent
                ? ['target' => '[data-guide="children"]', 'title' => __('Their children'), 'body' => __('A parent sees only these children, on every page they can open.')]
                : null,
            ['target' => '[data-guide="login-email"]', 'title' => __('Email'), 'body' => $parent
                ? __('What the parent types to sign in. It is filled from the parent\'s record if there is one. You can change it.')
                : __('What they type to sign in. It is filled from the staff record if there is one. You can change it.')],
            $parent
                ? null
                : ['target' => '[data-guide="login-role"]', 'title' => __('Role'), 'body' => __('Decides what they can see and do. The staff record takes the same role.')],
            $parent
                ? ['target' => '[data-guide="login-password"]', 'title' => __('First password'), 'body' => __(':password is filled in. It is the school\'s first password, the same as for staff. The parent must choose their own the first time they sign in.', ['password' => DefaultPassword::value()])]
                : ['target' => '[data-guide="login-password"]', 'title' => __('Password'), 'body' => __('A password is filled in for you. It must have at least 8 characters. You can type your own instead.')],
            ['target' => '[data-guide="suggest"]', 'title' => __('Suggest'), 'body' => __('Puts a new random password in the box.')],
            ['target' => '[data-guide="give-login-button"]', 'title' => __('Give login'), 'body' => __('Makes the login at once. The email and password are then shown one time, so you can write them down or read them out.')],
        ]));
    }

    /** @return list<array{target?: string, title: string, body: string}> */
    private function signIn(bool $isSelf): array
    {
        $parent = $this->audience === 'parent';

        // Your own login has no Block or Remove (the page hides both), so
        // the guide does not name them either.
        return array_values(array_filter([
            ['target' => '[data-guide="tabs"]', 'title' => __('Tabs'), 'body' => __('Sign-in is the login itself. Pages is what they can open. Signed in is where they are signed in right now.')],
            ['target' => '[data-guide="handover"]', 'title' => __('Give these to them'), 'body' => __('The new password is shown only this once. Write it down or read it out before you leave the page.')],
            ['target' => '[data-guide="unblock"]', 'title' => __('Unblock'), 'body' => __('This login is blocked. Unblock lets them sign in again with the same password.')],
            ['target' => '[data-guide="sign-in-details"]', 'title' => __('Sign-in details'), 'body' => $parent
                ? __('Change the email they sign in with, then press Save changes.')
                : __('Change the email or the role, then press Save changes. The role decides what they can open.')],
            ['target' => '[data-guide="channels"]', 'title' => __('Where they can sign in from'), 'body' => __('Untick School ERP or Phone app to stop the login there, then press Save. They are signed out there at once.')],
            ['target' => '[data-guide="password"]', 'title' => __('Reset password'), 'body' => $parent
                ? __('Nobody can read a password back. If it is forgotten, press Reset password: the first password is filled in, or press Suggest. Then press Set password.')
                : __('Nobody can read a password back. If it is forgotten, press Reset password, type or suggest a new one, and press Set password.')],
            $isSelf ? null : ['target' => '[data-guide="block"]', 'title' => __('Block login'), 'body' => __('Stops the login everywhere until you unblock it. Nothing is deleted. Add a reason if you like, then press Block now.')],
            $isSelf ? null : ['target' => '[data-guide="remove"]', 'title' => __('Remove login'), 'body' => $parent
                ? __('Takes the login away for good, after you say yes. The parent\'s record and the children\'s stay.')
                : __('Takes the login away for good, after you say yes. The staff record stays.')],
        ]));
    }

    /** @return list<array{target?: string, title: string, body: string}> */
    private function pages(): array
    {
        return array_values(array_filter([
            ['target' => '[data-guide="pages-intro"]', 'title' => __('What they can open'), 'body' => __('A ticked page is one they can open now. Their role decides this, unless you change a box here. A change here is for this one person only.')],
            ['target' => '[data-guide="pages-grid"]', 'title' => __('Tick or untick'), 'body' => __('Tick a page to give it, untick it to take it away. It is saved at once. The small boxes under a page are what they may change there, like Add or Edit.')],
            $this->audience === 'parent'
                ? ['target' => '[data-guide="pages-grid"]', 'title' => __('Only their children'), 'body' => __('Whatever you tick, a parent sees only their own children on it.')]
                : null,
            ['target' => '[data-guide="back-to-role"]', 'title' => __('Back to role'), 'body' => __('Shown once something is changed. It undoes every change made for this person, after you say yes.')],
        ]));
    }

    /** @return list<array{target?: string, title: string, body: string}> */
    private function sessions(): array
    {
        return [
            ['target' => '[data-guide="signed-in"]', 'title' => __('Signed in now'), 'body' => __('Every browser and phone where this login is signed in now, with when it was last used.')],
            ['target' => '[data-guide="sign-in-list"]', 'title' => __('Sign out'), 'body' => __('Sign out ends that one place. They can sign in again with their password.')],
            ['target' => '[data-guide="sign-out-everywhere"]', 'title' => __('Sign out everywhere'), 'body' => __('Ends every place at once, after you say yes.')],
        ];
    }

    /** @return list<array{target?: string, title: string, body: string}> */
    public function remove(): array
    {
        return [
            ['title' => __('Remove the login?'), 'body' => __('The login stops working at once, on the School ERP and on the phone app. The person\'s record is kept.')],
            ['title' => __('Remove login'), 'body' => __('The red button takes the login away now. To let them in again later, give a new login.')],
            ['title' => __('Cancel'), 'body' => __('Closes this box and changes nothing. To stop the login only for a while, use Block login instead.')],
        ];
    }
}
