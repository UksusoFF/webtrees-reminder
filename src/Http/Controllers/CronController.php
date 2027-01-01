<?php

namespace UksusoFF\WebtreesModules\Reminder\Http\Controllers;

use Exception;
use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\Fact;
use Fisharebest\Webtrees\Family;
use Fisharebest\Webtrees\Gedcom;
use Fisharebest\Webtrees\Date;
use Fisharebest\Webtrees\Http\Exceptions\HttpForbiddenException;
use Fisharebest\Webtrees\Http\Exceptions\HttpNotFoundException;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\NoReplyUser;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\CalendarService;
use Fisharebest\Webtrees\Services\EmailService;
use Fisharebest\Webtrees\Services\TreeService;
use Fisharebest\Webtrees\Services\UserService;
use Fisharebest\Webtrees\SiteUser;
use Fisharebest\Webtrees\Tree;
use Fisharebest\Webtrees\User;
use Fisharebest\Collection\Collection;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface;
use UksusoFF\WebtreesModules\Reminder\Helpers\AppHelper;
use UksusoFF\WebtreesModules\Reminder\Helpers\EventTypeHelper;
use UksusoFF\WebtreesModules\Reminder\Modules\ReminderModule;

class CronController implements RequestHandlerInterface
{
    public const ROUTE_PREFIX = 'reminder-cron';

    protected ReminderModule $module;

    protected TreeService $trees;

    protected CalendarService $events;

    protected UserService $users;

    protected EmailService $email;

    public function __construct(ReminderModule $module)
    {
        $this->module = $module;

        $this->trees = AppHelper::get(TreeService::class);
        $this->events = AppHelper::get(CalendarService::class);
        $this->users = AppHelper::get(UserService::class);
        $this->email = AppHelper::get(EmailService::class);
    }

    public function handle(Request $request): Response
    {
        try {
            switch ($request->getAttribute('action')) {
                case 'run':
                    return $this->run($request);
                default:
                    throw new HttpNotFoundException();
            }
        } catch (Exception $e) {
            Auth::logout();

            return response([
                'success' => false,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function run(Request $request): Response
    {
        if ($request->getQueryParams()['key'] !== $this->module->getSettingCronKey()) {
            throw new HttpForbiddenException();
        }

        $counter = 0;

        foreach ($this->users->all() as $user) {
            $reminders = [];

            if (filter_var($user->getPreference(ReminderModule::SETTING_EMAIL_NAME, 'false'), FILTER_VALIDATE_BOOLEAN)) {
                $reminders[] = 'email';
            }

            if (empty($reminders)) {
                continue;
            }

            Auth::login($user);
            I18N::init($user->getPreference(User::PREF_LANGUAGE, 'en'));

            $startJd = Registry::timestampFactory()->todayJulianDay();
            $endJd = Registry::timestampFactory()->todayJulianDay();

            foreach ($this->trees->all() as $tree) {
                $facts = $this->events->getEventsList(
                    $startJd,
                    $endJd,
                    implode(',', $this->module->getSettingEventTypes() ?: EventTypeHelper::getDefaultEvents()),
                    true,
                    'alpha',
                    $tree
                )->filter(static function(Fact $fact) {
                    $record = $fact->record();

                    if ($record instanceof Family) {
                        return $record->facts(Gedcom::DIVORCE_EVENTS)->isEmpty();
                    }

                    return true;
                });

                if ($facts->isNotEmpty()) {
                    $this->sendFacts($tree, $user, $facts, $reminders);
                    $counter++;
                }
            }
            Auth::logout();
        }

        return response([
            'success' => true,
            'count' => $counter,
        ]);
    }

    private function sendFacts(Tree $tree, User $user, Collection $facts, array $reminders): void
    {
        if (in_array('email', $reminders, true)) {
            $this->sendEmail($tree, $user, $facts);
        }
    }

    private function sendEmail(Tree $tree, User $user, Collection $facts): void
    {
        $subject = "{$tree->title()}: ". I18N::translate('Upcoming events');

        $html = view("{$this->module->name()}::email/facts", [
            'subject' => $subject,
            'items' => $this->groupFacts($facts),
        ]);

        $plain = str_replace(PHP_EOL, ' ', $html);
        $plain = preg_replace('/[[:blank:]]+/', ' ', $plain);
        $plain = str_replace(['<br/>', '<hr>'], [PHP_EOL, '----'], $plain);
        $plain = strip_tags($plain);

        $this->email->send(
            new SiteUser(),
            $user,
            new NoReplyUser(),
            $subject,
            $plain,
            $html
        );
    }

    /**
     * The facts in date order from today, grouped by their day and month, e.g. "12 May".
     *
     * @return array<string, list<Fact>>
     */
    private function groupFacts(Collection $facts): array
    {
        $today = Registry::timestampFactory()->now();
        $sortKey = static function(Fact $fact) use ($today): string {
            $date = $fact->date()->minimumDate();
            $month = max(1, $date->month());
            $day = max(1, $date->day());
            $year = $today->setDate($today->year, $month, $day)->startOfDay()->lessThan($today->startOfDay())
                ? $today->year + 1
                : $today->year;

            return sprintf('%04d%02d%02d', $year, $month, $day);
        };

        $sorted = $facts->array();
        usort($sorted, static fn(Fact $a, Fact $b): int => strcmp($sortKey($a), $sortKey($b)));

        $groups = [];

        foreach ($sorted as $fact) {
            $date = $fact->date()->minimumDate();
            $label = strip_tags((new Date(trim(($date->day() > 0 ? $date->day() . ' ' : '') . $date->gedcomMonth())))->display());
            $groups[$label][] = $fact;
        }

        return $groups;
    }
}
