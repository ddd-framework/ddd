<?php

declare(strict_types=1);

namespace DDD\Domain\Common\Services\Files;

use DDD\Domain\Common\Entities\Files\Sources\FileAudience;
use DDD\Domain\Common\Entities\Files\Sources\FileFacts;
use DDD\Domain\Common\Entities\Files\Sources\FileFlowDecision;
use DDD\Domain\Common\Entities\Files\Sources\FileFlowTarget;
use DDD\Infrastructure\Services\Service;

/**
 * The flow rule: may a file reach a destination. Every sink asks it before it writes or shows a file (a drive import,
 * a media library import, a picture for the model, the file route), after the source's read right and the
 * destination's write right, before any byte is read.
 *
 * This default restricts nothing: every file may go into every store, to the model and to the operator. What protects
 * a file is the read right of its source and the write right (or the owner's consent) of its destination. The default
 * only shapes how a file arrives: a copy into a PUBLIC store loses its metadata (isMetadataStrippedForAudience()), and
 * a PERSONAL file shown to the model or the operator is not kept durably. An application that wants a rule states it
 * in a class of the same path under its root namespace (`App\Domain\Common\Services\Files\FileFlowPolicyService`),
 * which replaces this one for every sink; decideFileFlowWithinItsAudience() is the rule "a copy never reaches more
 * people than see the file where it lies" ready to call from there.
 */
class FileFlowPolicyService extends Service
{
    public function decideFileFlow(FileFacts $fileFacts, FileFlowTarget $fileFlowTarget): FileFlowDecision
    {
        if (!$fileFlowTarget->isStore()) {
            return $this->decideFileFlowToViewer($fileFacts);
        }
        $fileFlowDecision = FileFlowDecision::allow();
        $fileFlowDecision->stripsMetadata = $this->isMetadataStrippedForAudience($fileFlowTarget->audience);
        return $fileFlowDecision;
    }

    /**
     * A file for the model or the operator: allowed; a PERSONAL file is not kept durably (a picture of it stays in
     * short-lived caches, a browser response is `private, no-store`).
     */
    public function decideFileFlowToViewer(FileFacts $fileFacts): FileFlowDecision
    {
        $fileFlowDecision = FileFlowDecision::allow();
        $fileFlowDecision->isDurableCopyAllowed = $fileFacts->audience !== FileAudience::PERSONAL;
        return $fileFlowDecision;
    }

    /**
     * The audience rule an application may adopt in its own flow rule: a file goes where the audience is as narrow as
     * its own or narrower (FileAudience::getRestrictionRank()), to the model and to the operator; a PERSONAL file and
     * a file or destination of unknown audience are copied nowhere. Not Core's default.
     */
    public function decideFileFlowWithinItsAudience(FileFacts $fileFacts, FileFlowTarget $fileFlowTarget): FileFlowDecision
    {
        if (!$fileFlowTarget->isStore()) {
            return $this->decideFileFlowToViewer($fileFacts);
        }
        if (!FileAudience::isKnown($fileFacts->audience) || !FileAudience::isKnown($fileFlowTarget->audience)) {
            return FileFlowDecision::refuse(sprintf(
                '%s was not copied: who may see the file or the destination is not known.',
                $fileFacts->fileReference->toString()
            ));
        }
        if ($fileFacts->audience === FileAudience::PERSONAL) {
            return FileFlowDecision::refuse(sprintf(
                '%s was not copied: it is a person\'s own file and stays where it is. It can be looked at and read in place.',
                $fileFacts->fileReference->toString()
            ));
        }
        $sourceRank = FileAudience::getRestrictionRank($fileFacts->audience);
        $targetRank = FileAudience::getRestrictionRank($fileFlowTarget->audience);
        if ($targetRank < $sourceRank) {
            return FileFlowDecision::refuse(sprintf(
                '%s was not copied: more people see %s than see the file where it lies.',
                $fileFacts->fileReference->toString(),
                $fileFlowTarget->containerLabel ?? 'the destination'
            ));
        }
        $fileFlowDecision = FileFlowDecision::allow();
        $fileFlowDecision->stripsMetadata = $this->isMetadataStrippedForAudience($fileFlowTarget->audience);
        return $fileFlowDecision;
    }

    /**
     * Whether a copy that lands in a destination of this audience loses its metadata (EXIF: place, time, device).
     * A file that becomes public does; everything narrower keeps what helps the people who work with it.
     */
    public function isMetadataStrippedForAudience(?string $audience): bool
    {
        return $audience === FileAudience::PUBLIC;
    }
}
