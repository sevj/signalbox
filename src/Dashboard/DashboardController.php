<?php

declare(strict_types=1);

namespace Signalbox\Dashboard;

use Signalbox\Dashboard\Home\HomeStatus;
use Signalbox\Error\Category;
use Signalbox\Health\HealthCheck;
use Signalbox\Health\HealthChecks;
use Signalbox\Http\PartnerRegistry;
use Signalbox\Limit\ClientLimits;
use Signalbox\Log\BlockedAddresses;
use Switchyard\Ui\Form\FormGuard;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;

/**
 * @internal
 */
final readonly class DashboardController
{
    private const array RESULTS = ['failed', 'succeeded', 'replayed', 'held'];
    private const int SENDS_PAGE = 100;
    private const array PERIODS = ['1h', '24h', '7d'];
    private const array CHANNELS = ['http', 'mail', 'sms', 'chat', 'file'];
    private const array GROUPS = [SendGroups::BY_CAUSE, SendGroups::BY_ENDPOINT, 'none'];
    private const int GROUPS_PAGE = 25;

    public function __construct(
        private Board $board,
        private PartnerRegistry $partners,
        private HealthChecks $health,
        private Access $access,
        private Environment $twig,
        private UrlGeneratorInterface $urls,
        private FormGuard $guard,
        private HomeStatus $home,
        private ?BlockedAddresses $blocked = null,
        private string $maskRecipients = 'viewers',
        private ?ClientLimits $limits = null,
        private ?SendGroups $groups = null,
        private ?CauseExtension $causes = null,
    ) {
    }

    #[Route('', name: 'signalbox_home', methods: ['GET'])]
    public function home(): Response
    {
        $this->access->require(Access::VIEW);

        return $this->render('home.html.twig', ['status' => $this->home->current()]);
    }

    #[Route('/partners', name: 'signalbox_partners', methods: ['GET'])]
    public function partners(): Response
    {
        $this->access->require(Access::VIEW);
        $now = new \DateTimeImmutable();
        $rows = $this->board->partners($now);

        return $this->render('partners.html.twig', [
            'rows' => $rows,
            'figures' => $this->board->figures($rows, $now),
        ]);
    }

    #[Route('/partners/{name}', name: 'signalbox_partner', methods: ['GET'])]
    public function partner(Request $request, string $name): Response
    {
        $this->access->require(Access::VIEW);
        $this->knownPartner($name);

        return $this->render('partner.html.twig', [
            'partner' => $this->board->partner($name, new \DateTimeImmutable()),
            'quota' => null === $this->limits || !$this->limits->limited($name) ? null : [
                'usage' => $this->limits->usage($name),
                'blocked_until' => $this->limits->blockedUntil($name),
                'held' => $this->board->heldSince($name, new \DateTimeImmutable('-1 hour')),
            ],
            'checks' => array_values(array_filter($this->health->all(), static fn (HealthCheck $check): bool => $check->partner === $name)),
            'can_operate' => $this->access->can(Access::OPERATE),
            'done' => $request->query->getString('done'),
            'error' => $request->query->getString('error'),
        ]);
    }

    #[Route('/partners/{name}/test', name: 'signalbox_partner_test', methods: ['POST'])]
    public function test(Request $request, string $name): RedirectResponse
    {
        return $this->act($request, $name, 'signalbox_partner_test', 'tested', function () use ($name): void {
            $this->partners->tokens($name)?->renew();
            $path = $this->partners->settings($name)['health_path'];
            if (null !== $path) {
                $this->partners->client($name)->request('GET', $path)->getContent();
            }
        });
    }

    #[Route('/partners/{name}/renew', name: 'signalbox_partner_renew', methods: ['POST'])]
    public function renew(Request $request, string $name): RedirectResponse
    {
        return $this->act($request, $name, 'signalbox_partner_renew', 'renewed', function () use ($name): void {
            $tokens = $this->partners->tokens($name) ?? throw new NotFoundHttpException(\sprintf('The partner "%s" does not use tokens.', $name));
            $tokens->renew();
        });
    }

    #[Route('/problems', name: 'signalbox_problems', methods: ['GET'])]
    public function problems(Request $request): Response
    {
        $this->access->require(Access::VIEW);
        $filters = [
            'partner' => $this->choice($request, 'partner', $this->partners->names()),
            'category' => $this->choice($request, 'category', array_map(static fn (Category $c): string => $c->value, Category::cases())),
            'state' => $this->choice($request, 'state', ['open', 'resolved']),
        ];

        $rows = $this->board->problems($filters, new \DateTimeImmutable());
        $this->causes?->preload($rows);

        return $this->render('problems.html.twig', [
            'rows' => $rows,
            'filters' => $filters,
            'partners' => $this->partners->names(),
            'categories' => Category::cases(),
        ]);
    }

    #[Route('/problems/{id}', name: 'signalbox_problem', methods: ['GET'])]
    public function problem(string $id): Response
    {
        $this->access->require(Access::VIEW);
        $problem = $this->board->problem($id, new \DateTimeImmutable()) ?? throw new NotFoundHttpException(\sprintf('No problem "%s".', $id));

        $this->causes?->preload($problem);

        return $this->render('problem.html.twig', ['problem' => $problem]);
    }

    #[Route('/sends', name: 'signalbox_sends', methods: ['GET'])]
    public function sends(Request $request): Response
    {
        $this->access->require(Access::VIEW);
        $filters = [
            'partner' => $this->text($request, 'partner'),
            'channel' => $this->choice($request, 'channel', self::CHANNELS),
            'result' => $this->choice($request, 'result', self::RESULTS),
            'category' => $this->choice($request, 'category', array_map(static fn (Category $c): string => $c->value, Category::cases())),
            'cause' => $this->text($request, 'cause'),
            'work' => $this->text($request, 'work'),
            'endpoint' => $this->text($request, 'endpoint'),
            'method' => $this->text($request, 'method'),
            'tag' => $this->text($request, 'tag'),
            'period' => $this->choice($request, 'period', self::PERIODS) ?? '24h',
        ];
        // A link to the sends of one cause or one request lands on its list, not on a single group.
        $narrowed = null !== $filters['cause'] || null !== $filters['work'] || null !== $filters['endpoint'];
        $group = null === $this->groups ? 'none' : ($this->choice($request, 'group', self::GROUPS) ?? ($narrowed ? 'none' : SendGroups::BY_CAUSE));

        $page = max(1, $request->query->getInt('page', 1));
        // One more than a page, to know whether a next page exists.
        $size = 'none' === $group ? self::SENDS_PAGE : self::GROUPS_PAGE;
        $rows = null !== $this->groups && 'none' !== $group
            ? $this->groups->groups($filters, $group, $size, ($page - 1) * $size)
            : $this->board->sends($filters, $size + 1, ($page - 1) * $size);
        $choices = $this->board->sendChoices();

        $hasNext = \count($rows) > $size;
        $rows = \array_slice($rows, 0, $size);
        $this->causes?->preload($rows);

        return $this->render('sends.html.twig', [
            'rows' => $rows,
            'group' => $group,
            'groups' => null === $this->groups ? [] : self::GROUPS,
            'page' => $page,
            'has_next' => $hasNext,
            'filters' => $filters,
            'partners' => array_values(array_unique([...$choices['partners'], ...$this->partners->names()])),
            'categories' => Category::cases(),
            'results' => self::RESULTS,
            'periods' => self::PERIODS,
            'channels' => array_values(array_intersect(self::CHANNELS, [...$choices['channels'], ...(null !== $filters['channel'] ? [$filters['channel']] : [])])),
            'mask' => $this->mask(),
        ]);
    }

    #[Route('/sends/{id}', name: 'signalbox_send', methods: ['GET'])]
    public function send(string $id): Response
    {
        $this->access->require(Access::VIEW);
        $send = $this->board->send($id) ?? throw new NotFoundHttpException(\sprintf('No send "%s".', $id));

        return $this->render('send.html.twig', [
            'send' => $send,
            'mask' => $this->mask(),
            'settings' => \is_string($send['partner']) && $this->partners->has($send['partner']) ? $this->partners->settings($send['partner']) : null,
        ]);
    }

    #[Route('/blocked', name: 'signalbox_blocked', methods: ['GET'])]
    public function blocked(Request $request): Response
    {
        $this->access->require(Access::VIEW);

        return $this->render('blocked.html.twig', [
            'rows' => $this->blocked?->all() ?? [],
            'can_operate' => $this->access->can(Access::OPERATE),
            'mask' => $this->mask(),
            'done' => $request->query->getString('done'),
        ]);
    }

    #[Route('/blocked/add', name: 'signalbox_blocked_add', methods: ['POST'])]
    public function block(Request $request): RedirectResponse
    {
        $this->access->require(Access::OPERATE);
        $this->guard->check($request, 'signalbox_blocked_add');
        $address = trim($request->request->getString('address'));
        if ('' !== $address && null !== $this->blocked) {
            $detail = mb_substr(trim($request->request->getString('detail')), 0, 300);
            $this->blocked->block($address, str_contains($address, '@') ? 'mail' : 'sms', BlockedAddresses::OPERATOR, '' === $detail ? null : $detail, $this->access->operator());
        }

        return new RedirectResponse($this->urls->generate('signalbox_blocked', ['done' => 'blocked']));
    }

    #[Route('/blocked/remove', name: 'signalbox_blocked_remove', methods: ['POST'])]
    public function unblock(Request $request): RedirectResponse
    {
        $this->access->require(Access::OPERATE);
        $address = $request->request->getString('address');
        $this->guard->check($request, 'signalbox_blocked_remove', BlockedAddresses::normalize($address));
        $this->blocked?->unblock($address);

        return new RedirectResponse($this->urls->generate('signalbox_blocked', ['done' => 'unblocked']));
    }

    /**
     * The health page moved to Signalbox's block of the suite's general page.
     */
    #[Route('/health', name: 'signalbox_health', methods: ['GET'])]
    public function health(): RedirectResponse
    {
        return new RedirectResponse(SuiteHealth::url($this->urls), 301);
    }

    private function act(Request $request, string $name, string $action, string $done, \Closure $work): RedirectResponse
    {
        $this->access->require(Access::OPERATE);
        $this->guard->check($request, $action, $name);
        $this->knownPartner($name);

        try {
            $work();
            $query = ['done' => $done];
        } catch (\Throwable $e) {
            $query = ['error' => mb_substr($e->getMessage(), 0, 400)];
        }

        return new RedirectResponse($this->urls->generate('signalbox_partner', ['name' => $name] + $query));
    }

    private function mask(): bool
    {
        return match ($this->maskRecipients) {
            'everyone' => true,
            'nobody' => false,
            default => !$this->access->can(Access::OPERATE),
        };
    }

    private function knownPartner(string $name): void
    {
        if (!$this->partners->has($name)) {
            throw new NotFoundHttpException(\sprintf('No partner "%s".', $name));
        }
    }

    /**
     * @param list<string> $allowed
     */
    private function choice(Request $request, string $name, array $allowed): ?string
    {
        $value = $request->query->getString($name);

        return \in_array($value, $allowed, true) ? $value : null;
    }

    private function text(Request $request, string $name): ?string
    {
        $value = trim($request->query->getString($name));

        return '' === $value ? null : mb_substr($value, 0, 120);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function render(string $template, array $context): Response
    {
        return new Response($this->twig->render('@Signalbox/'.$template, $context));
    }
}
