<?php

declare(strict_types=1);

/*
 * This file is part of wsc_swplugin_aiseotools.
 *
 * (c) Christian Säum <Christian.Saeum@Web-SEO-Consulting.eu> - Web-SEO-Consulting.eu
 *
 * This source file is subject to the GNU Affero General Public License v3
 * that is bundled with this source code in the file LICENSE.
 */

namespace WSC\WSCSWPluginAiSeoTools\Command;

use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;
use WSC\WSCSWPluginAiSeoTools\Message\ScanMediaForAiContentMessage;
use WSC\WSCSWPluginAiSeoTools\Service\CustomFieldsInstaller;

/**
 * Stellt für bereits vorhandene Medien nachträglich den C2PA-Scan in die Queue
 * (dieselbe Message wie beim Upload, Abarbeitung durch den bestehenden Worker).
 *
 * Der Scan setzt den KI-Status ausschließlich auf true und überschreibt nie einen
 * manuell gesetzten KI-Typ. Ohne --force werden Medien übersprungen, die bereits als
 * KI erkannt oder manuell klassifiziert sind.
 */
#[AsCommand(
    name: 'wsc:ai-seo:scan-media',
    description: 'Scannt vorhandene Bilder nachträglich auf KI-Herkunft (C2PA)'
)]
class ScanMediaCommand extends Command
{
    private const BATCH_SIZE = 100;

    /**
     * @param EntityRepository<EntityCollection<Entity>> $mediaRepository
     */
    public function __construct(
        private readonly EntityRepository $mediaRepository,
        private readonly MessageBusInterface $messageBus,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Nur zählen, nichts in die Queue stellen')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Auch bereits erkannte und manuell klassifizierte Medien erneut scannen');
    }

    /**
     * Entscheidet, ob ein Medium in die Queue gestellt wird. Gibt den Grund des
     * Überspringens zurück oder null, wenn gescannt werden soll.
     */
    public static function skipReason(MediaEntity $media, bool $force): ?string
    {
        // Private Medien (interne Admin-Uploads) sind nicht Teil der Kennzeichnungspflicht.
        if ($media->isPrivate() || $media->getPath() === null || $media->getPath() === '') {
            return 'private';
        }

        if (!str_starts_with((string) $media->getMimeType(), 'image/')) {
            return 'no-image';
        }

        if ($force) {
            return null;
        }

        $customFields = $media->getCustomFields() ?? [];
        $aiType = $customFields[CustomFieldsInstaller::FIELD_MEDIA_AI_TYPE] ?? null;

        if (($customFields[CustomFieldsInstaller::FIELD_MEDIA_AI_STATUS] ?? null) === true
            || (is_string($aiType) && $aiType !== '')) {
            return 'classified';
        }

        return null;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');
        $force = (bool) $input->getOption('force');
        $context = Context::createDefaultContext();

        $counts = ['examined' => 0, 'queued' => 0, 'private' => 0, 'no-image' => 0, 'classified' => 0];
        $offset = 0;

        try {
            do {
                $criteria = new Criteria();
                $criteria->setLimit(self::BATCH_SIZE);
                $criteria->setOffset($offset);
                $criteria->addSorting(new FieldSorting('id'));
                $criteria->setTotalCountMode(Criteria::TOTAL_COUNT_MODE_NONE);

                $batch = $this->mediaRepository->search($criteria, $context)->getEntities();

                foreach ($batch as $media) {
                    if (!$media instanceof MediaEntity) {
                        continue;
                    }

                    ++$counts['examined'];
                    $reason = self::skipReason($media, $force);

                    if ($reason !== null) {
                        ++$counts[$reason];
                        continue;
                    }

                    ++$counts['queued'];
                    if (!$dryRun) {
                        $this->messageBus->dispatch(new ScanMediaForAiContentMessage($media->getId()));
                    }
                }

                $offset += self::BATCH_SIZE;
            } while ($batch->count() === self::BATCH_SIZE);
        } catch (\Throwable $e) {
            $io->error('Scan abgebrochen: ' . $e->getMessage());

            return Command::FAILURE;
        }

        $io->definitionList(
            ['Geprüfte Medien' => (string) $counts['examined']],
            [($dryRun ? 'Würden gescannt' : 'In die Queue gestellt') => (string) $counts['queued']],
            ['Übersprungen (bereits erkannt/klassifiziert)' => (string) $counts['classified']],
            ['Übersprungen (kein Bild)' => (string) $counts['no-image']],
            ['Übersprungen (privat)' => (string) $counts['private']],
        );

        if ($dryRun) {
            $io->note('Trockenlauf: Es wurde nichts in die Queue gestellt.');
        } elseif ($counts['queued'] > 0) {
            $io->success('Die Scans laufen über den Worker (bin/console messenger:consume async).');
        }

        return Command::SUCCESS;
    }
}
