<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Untrusted;

/**
 * The pages of a document without pages of its own (Word, OpenDocument text, plain text), built while its paragraphs
 * are read: a page holds up to `$pageCharacters` characters and breaks between paragraphs; a longer paragraph is cut
 * into pages of `$pageCharacters` (never one long page); runs of empty paragraphs keep one empty line. At most
 * `$maxPages` pages are kept; later text is only counted ({@see countTotalPages()}). The kept text is charged against
 * the document's {@see DocumentTextOutputBudget}, line ends included; what the budget cuts marks {@see $isTruncated}.
 * Holds the state of one extraction only: never shared, never serialised.
 */
class DocumentTextFlowPages
{
    /** @var string[] The kept pages, in order */
    public array $pageTexts = [];

    /** @var int Characters of all non-empty paragraphs and their line ends, also those past the kept pages */
    public int $totalCharacters = 0;

    /** @var bool Text of a kept page was cut by the document budget */
    public bool $isTruncated = false;

    protected string $currentPageText = '';

    protected int $currentPageCharacters = 0;

    protected bool $isPreviousParagraphEmpty = false;

    public function __construct(
        public int $maxPages,
        public DocumentTextOutputBudget $documentTextOutputBudget,
        public int $pageCharacters = DocumentText::FLOW_PAGE_CHARACTERS
    ) {
        $this->maxPages = max(0, $maxPages);
        $this->pageCharacters = max(1, $pageCharacters);
    }

    /** Whether no further text is kept (all pages full or the budget spent); text is still counted. */
    public function isFull(): bool
    {
        return count($this->pageTexts) >= $this->maxPages || $this->documentTextOutputBudget->isSpent();
    }

    /**
     * How many characters of an open paragraph are worth buffering: what the kept pages and the budget can still take,
     * and one more, so a paragraph the budget cannot hold whole is cut by the budget (and marked) instead of silently
     * by the buffer; 0 once the pages are full.
     */
    public function findCharactersWorthBuffering(): int
    {
        if ($this->isFull()) {
            return 0;
        }
        return min(
            $this->documentTextOutputBudget->remainingCharacters,
            ($this->maxPages - count($this->pageTexts)) * $this->pageCharacters - $this->currentPageCharacters
        ) + 1;
    }

    /**
     * Adds one paragraph. `$countedCharacters` is the paragraph's full length when the caller buffered only the part
     * {@see findCharactersWorthBuffering()} allowed (null = the length of `$paragraphText`).
     */
    public function addParagraph(string $paragraphText, ?int $countedCharacters = null): void
    {
        $paragraphText = rtrim($paragraphText);
        $paragraphCharacters = mb_strlen($paragraphText);
        if ($paragraphCharacters === 0 && ($countedCharacters ?? 0) === 0) {
            if ($this->isPreviousParagraphEmpty) {
                return;
            }
            $this->isPreviousParagraphEmpty = true;
        } else {
            $this->isPreviousParagraphEmpty = false;
        }
        $this->totalCharacters += max($paragraphCharacters, $countedCharacters ?? 0) + 1;
        if ($this->isFull()) {
            return;
        }
        if ($this->currentPageCharacters > 0 && $this->currentPageCharacters + 1 + $paragraphCharacters > $this->pageCharacters) {
            $this->closeCurrentPage();
        }
        $offset = 0;
        while (!$this->isFull() && $paragraphCharacters - $offset > $this->pageCharacters - $this->currentPageCharacters) {
            $sliceCharacters = $this->pageCharacters - $this->currentPageCharacters;
            $this->appendToCurrentPage(mb_substr($paragraphText, $offset, $sliceCharacters));
            $offset += $sliceCharacters;
            $this->closeCurrentPage();
        }
        if (!$this->isFull()) {
            $this->appendToCurrentPage($offset > 0 ? mb_substr($paragraphText, $offset) : $paragraphText);
        }
    }

    /** Closes the open page; call once after the last paragraph. */
    public function finishPages(): void
    {
        if (trim($this->currentPageText) !== '' && count($this->pageTexts) < $this->maxPages) {
            $this->pageTexts[] = rtrim($this->currentPageText);
        }
        $this->currentPageText = '';
        $this->currentPageCharacters = 0;
    }

    /** All pages of the document: the kept ones, at least as many as its counted characters fill. */
    public function countTotalPages(): int
    {
        return max(count($this->pageTexts), (int)ceil($this->totalCharacters / $this->pageCharacters));
    }

    protected function appendToCurrentPage(string $text): void
    {
        $separator = $this->currentPageText === '' ? '' : "\n";
        $keptText = $this->documentTextOutputBudget->takeText($separator . $text);
        if (mb_strlen($keptText) < mb_strlen($separator . $text)) {
            $this->isTruncated = true;
        }
        $this->currentPageText .= $keptText;
        $this->currentPageCharacters += mb_strlen($keptText);
    }

    protected function closeCurrentPage(): void
    {
        if (count($this->pageTexts) < $this->maxPages) {
            $this->pageTexts[] = rtrim($this->currentPageText);
        }
        $this->currentPageText = '';
        $this->currentPageCharacters = 0;
    }
}
