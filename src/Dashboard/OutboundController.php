<?php

declare(strict_types=1);

namespace Signalbox\Dashboard;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;

/**
 * The outbound screens: the file channels Signalbox drops into, and each one's drops with their answers.
 *
 * @internal
 */
final readonly class OutboundController
{
    public function __construct(
        private Outbound $outbound,
        private Access $access,
        private Environment $twig,
        private ?Callers $callers = null,
    ) {
    }

    #[Route('/callers', name: 'signalbox_callers', methods: ['GET'])]
    public function callers(): Response
    {
        $this->access->require(Access::VIEW);

        return new Response($this->twig->render('@Signalbox/callers.html.twig', ['rows' => $this->callers?->rows(new \DateTimeImmutable()) ?? []]));
    }

    #[Route('/outbound', name: 'signalbox_outbound', methods: ['GET'])]
    public function channels(): Response
    {
        $this->access->require(Access::VIEW);

        return new Response($this->twig->render('@Signalbox/outbound.html.twig', ['rows' => $this->outbound->channels(new \DateTimeImmutable())]));
    }

    #[Route('/outbound/{name}', name: 'signalbox_outbound_channel', methods: ['GET'])]
    public function channel(string $name): Response
    {
        $this->access->require(Access::VIEW);
        if (!$this->outbound->has($name)) {
            throw new NotFoundHttpException(\sprintf('No file channel "%s".', $name));
        }
        $now = new \DateTimeImmutable();

        return new Response($this->twig->render('@Signalbox/outbound_channel.html.twig', [
            'c' => $this->outbound->channel($name, $now),
            'drops' => $this->outbound->drops($name, $now),
            'orphans' => $this->outbound->orphans($name),
        ]));
    }
}
