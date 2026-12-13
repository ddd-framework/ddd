<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Untrusted;

/**
 * The pages of a document without pages of its own (Word, OpenDocument text, plain text), built while its paragraphs
 * are read: a page holds up to `$pageCharacters` characters (line ends included) and breaks between paragraphs; a
 * longer paragraph is cut into pages of `$pageCharacters` (never one long page); runs of empty paragraphs keep one
 * empty line. The pagination runs over the whole document, also past the kept pages: the first `$maxPages` pages are
 * kept, the later ones are only counted ({@see countTotalPages()}), so the count is the pages the document really has,
 * paragraph boundaries included. The kept text is charged against the document's {@see DocumentTextOutputBudget}.
 * Any text not kept (a page past `$maxPages`, a cut by the budget, a paragraph the caller buffered only in part) sets
 * {@see $isTruncated}. Holds the state of one extraction only: never shared, never serialised.
 */
class DocumentTextFlowPages
{
    /** @var string[] The kept pages, in order */
    public array $pageTexts = [];

    /** @var bool Text of the document is not in the kept pages (past them, or cut by the budget) */
    public bool $isTruncated = false;

    /** @var int The pages closed so far, kept or only counted */
    protected int $closedPageCount = 0;

    protected string $currentPageText = '';

    /** @var int The characters of the open page, kept or only counted */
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

    /** Whether no further text is kept (all pages full or the budget spent); text is still paginated and counted. */
    public function isFull(): bool
    {
        return $this->closedPageCount >= $this->maxPages || $this->documentTextOutputBudget->isSpent();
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
            ($this->maxPages - $this->closedPageCount) * $this->pageCharacters - $this->currentPageCharacters
        ) + 1;
    }

    /**
     * Adds one paragraph. `$countedCharacters` is the paragraph's full length when the caller buffered only the part
     * {@see findCharactersWorthBuffering()} allowed (null = the length of `$paragraphText`); the characters not given
     * are paginated like the others and mark the pages truncated.
     */
    public function addParagraph(string $paragraphText, ?int $countedCharacters = null): void
    {
        $paragraphText = rtrim($paragraphText);
        $givenCharacters = mb_strlen($paragraphText);
        $paragraphCharacters = max($givenCharacters, $countedCharacters ?? 0);
        if ($paragraphCharacters === 0) {
            if ($this->isPreviousParagraphEmpty) {
                return;
            }
            $this->isPreviousParagraphEmpty = true;
        } else {
            $this->isPreviousParagraphEmpty = false;
        }
        if ($this->currentPageCharacters > 0 && $this->currentPageCharacters + 1 + $paragraphCharacters > $this->pageCharacters) {
            $this->closeCurrentPage();
        }
        if ($this->currentPageCharacters > 0) {
            $this->appendToCurrentPage("\n", 1);
        }
        $offset = 0;
        while ($paragraphCharacters - $offset > $this->pageCharacters - $this->currentPageCharacters) {
            $sliceCharacters = $this->pageCharacters - $this->currentPageCharacters;
            $this->appendParagraphSlice($paragraphText, $givenCharacters, $offset, $sliceCharacters);
            $offset += $sliceCharacters;
            $this->closeCurrentPage();
        }
        $this->appendParagraphSlice($paragraphText, $givenCharacters, $offset, $paragraphCharacters - $offset);
    }

    /** Closes the open page; call once after the last paragraph. */
    public function finishPages(): void
    {
        if ($this->currentPageCharacters > 0) {
            $this->closeCurrentPage();
        }
    }

    /** All pages of the document: the kept ones and those only counted (the open page included). */
    public function countTotalPages(): int
    {
        return $this->closedPageCount + ($this->currentPageCharacters > 0 ? 1 : 0);
    }

    /** Appends `$sliceCharacters` characters of the paragraph from `$offset` (those past the given text are only counted). */
    protected function appendParagraphSlice(string $paragraphText, int $givenCharacters, int $offset, int $sliceCharacters): void
    {
        if ($sliceCharacters <= 0) {
            return;
        }
        $givenSlice = $offset < $givenCharacters ? mb_substr($paragraphText, $offset, $sliceCharacters) : '';
        $this->appendToCurrentPage($givenSlice, $sliceCharacters);
    }

    /** Adds `$countedCharacters` to the open page, of which `$text` is kept while the page is kept and the budget lasts. */
    protected function appendToCurrentPage(string $text, int $countedCharacters): void
    {
        $this->currentPageCharacters += $countedCharacters;
        if ($this->closedPageCount >= $this->maxPages) {
            $this->isTruncated = true;
            return;
        }
        $keptText = $this->documentTextOutputBudget->takeText($text);
        if (mb_strlen($keptText) < $countedCharacters) {
            $this->isTruncated = true;
        }
        $this->currentPageText .= $keptText;
    }

    protected function closeCurrentPage(): void
    {
        if ($this->closedPageCount < $this->maxPages) {
            $this->pageTexts[] = rtrim($this->currentPageText);
        }
        $this->closedPageCount++;
        $this->currentPageText = '';
        $this->currentPageCharacters = 0;
    }
}
