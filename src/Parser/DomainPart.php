<?php

namespace Egulias\EmailValidator\Parser;

use Doctrine\Common\Lexer\Token;
use Egulias\EmailValidator\EmailLexer;
use Egulias\EmailValidator\Warning\TLD;
use Egulias\EmailValidator\Warning\Warning;
use Egulias\EmailValidator\Result\Result;
use Egulias\EmailValidator\Result\InvalidEmail;
use Egulias\EmailValidator\Result\Reason\DotAtEnd;
use Egulias\EmailValidator\Result\Reason\DotAtStart;
use Egulias\EmailValidator\Warning\DeprecatedComment;
use Egulias\EmailValidator\Result\Reason\CRLFAtTheEnd;
use Egulias\EmailValidator\Result\Reason\LabelTooLong;
use Egulias\EmailValidator\Result\Reason\NoDomainPart;
use Egulias\EmailValidator\Result\Reason\ConsecutiveAt;
use Egulias\EmailValidator\Result\Reason\DomainTooLong;
use Egulias\EmailValidator\Result\Reason\AtextAfterCFWS;
use Egulias\EmailValidator\Result\Reason\CharNotAllowed;
use Egulias\EmailValidator\Result\Reason\ConsecutiveDot;
use Egulias\EmailValidator\Result\Reason\DomainHyphened;
use Egulias\EmailValidator\Result\Reason\ExpectingATEXT;
use Egulias\EmailValidator\Parser\CommentStrategy\DomainComment;
use Egulias\EmailValidator\Result\Reason\ExpectingDomainLiteralClose;
use Egulias\EmailValidator\Parser\DomainLiteral as DomainLiteralParser;

class DomainPart extends PartParser
{
    public const DOMAIN_MAX_LENGTH = 253;
    public const LABEL_MAX_LENGTH = 63;

    private const NOT_ALLOWED_CHARS = [
        EmailLexer::S_BACKSLASH => true,
        EmailLexer::S_SLASH => true,
    ];

    private const VALID_DOMAIN_TOKENS = [
        EmailLexer::GENERIC => true,
        EmailLexer::S_HYPHEN => true,
        EmailLexer::S_DOT => true,
        EmailLexer::S_SP => true,
        EmailLexer::S_HTAB => true,
        EmailLexer::CRLF => true,
    ];

    private const VALID_DOMAIN_TOKENS_WITH_COMMENTS = [
        EmailLexer::GENERIC => true,
        EmailLexer::S_HYPHEN => true,
        EmailLexer::S_DOT => true,
        EmailLexer::S_SP => true,
        EmailLexer::S_HTAB => true,
        EmailLexer::CRLF => true,
        EmailLexer::S_OPENPARENTHESIS => true,
        EmailLexer::S_CLOSEPARENTHESIS => true,
    ];

    /**
     * @var string
     */
    protected $domainPart = '';

    /**
     * @var string
     */
    protected $label = '';

    /**
     * @var Token<int, string>|null
     */
    private ?Token $lastNonFWS = null;

    public function parse(): Result
    {
        $this->lastNonFWS = null;
        $this->lexer->clearRecorded();
        $this->lexer->startRecording();

        $this->lexer->moveNext();

        $domainChecks = $this->performDomainStartChecks();
        if ($domainChecks->isInvalid()) {
            return $domainChecks;
        }

        if ($this->lexer->current->type === EmailLexer::S_AT) {
            return new InvalidEmail(new ConsecutiveAt(), $this->lexer->current->value);
        }

        $result = $this->doParseDomainPart();
        if ($result->isInvalid()) {
            return $result;
        }

        $end = $this->checkEndOfDomain();
        if ($end->isInvalid()) {
            return $end;
        }

        $this->lexer->stopRecording();
        $this->domainPart = $this->lexer->getAccumulatedValues();

        $length = strlen($this->domainPart);
        if ($length > self::DOMAIN_MAX_LENGTH) {
            return new InvalidEmail(new DomainTooLong(), $this->lexer->current->value);
        }

        return $this->validEmail();
    }

    protected function allowsFWS(): bool
    {
        return true;
    }

    private function checkEndOfDomain(): Result
    {
        $prev = $this->lastNonFWS ?? $this->lexer->getPrevious();
        if ($prev->type === EmailLexer::S_AT) {
            return new InvalidEmail(new NoDomainPart(), $this->lexer->current->value);
        }
        if ($prev->type === EmailLexer::S_DOT) {
            return new InvalidEmail(new DotAtEnd(), $this->lexer->current->value);
        }
        if ($prev->type === EmailLexer::S_HYPHEN) {
            return new InvalidEmail(new DomainHyphened('Hypen found at the end of the domain'), $prev->value);
        }

        if ($this->lexer->current->type === EmailLexer::S_SP) {
            return new InvalidEmail(new CRLFAtTheEnd(), $prev->value);
        }
        return $this->validEmail();
    }

    private function performDomainStartChecks(): Result
    {
        $invalidTokens = $this->checkInvalidTokensAfterAT();
        if ($invalidTokens->isInvalid()) {
            return $invalidTokens;
        }

        $missingDomain = $this->checkEmptyDomain();
        if ($missingDomain->isInvalid()) {
            return $missingDomain;
        }

        if ($this->lexer->current->type === EmailLexer::S_OPENPARENTHESIS) {
            $this->warnings[DeprecatedComment::CODE] = new DeprecatedComment();
        }
        return $this->validEmail();
    }

    private function checkEmptyDomain(): Result
    {
        if ($this->lexer->current->type === EmailLexer::S_EMPTY) {
            return new InvalidEmail(new NoDomainPart(), $this->lexer->current->value);
        }

        return $this->validEmail();
    }

    private function checkInvalidTokensAfterAT(): Result
    {
        if ($this->lexer->current->type === EmailLexer::S_DOT) {
            return new InvalidEmail(new DotAtStart(), $this->lexer->current->value);
        }
        if ($this->lexer->current->type === EmailLexer::S_HYPHEN) {
            return new InvalidEmail(new DomainHyphened('After AT'), $this->lexer->current->value);
        }
        return $this->validEmail();
    }

    protected function parseComments(): Result
    {
        $commentParser = new Comment($this->lexer, new DomainComment());
        $result = $commentParser->parse();
        $this->addWarnings($commentParser->getWarnings());

        return $result;
    }

    protected function doParseDomainPart(): Result
    {
        $tldMissing = true;
        $hasComments = false;
        $domain = '';
        $lastNonFWS = $this->lexer->getPrevious();
        do {
            $prev = $this->lexer->getPrevious();

            $preCommentResult = $this->checkPreCommentRules($lastNonFWS);
            if ($preCommentResult->isInvalid()) {
                return $preCommentResult;
            }

            if ($this->isCommentToken()) {
                $hasComments = true;
                $commentsResult = $this->parseComments();

                //Invalid comment parsing
                if ($commentsResult->isInvalid()) {
                    return $commentsResult;
                }
            }

            $dotHyphenResult = $this->checkDotAndHyphenRules($prev, $lastNonFWS);
            if ($dotHyphenResult->isInvalid()) {
                return $dotHyphenResult;
            }

            if ($this->lexer->current->type === EmailLexer::S_OPENBRACKET) {
                return $this->parseDomainLiteralSection($lastNonFWS, $tldMissing);
            }

            $labelAndFwsResult = $this->checkLabelAndDomainFWS($lastNonFWS);
            if ($labelAndFwsResult->isInvalid()) {
                return $labelAndFwsResult;
            }

            $domain .= $this->lexer->current->value;

            if ($this->isTldToken($lastNonFWS)) {
                $tldMissing = false;
            }

            $exceptionsResult = $this->checkDomainPartExceptions($prev, $hasComments);
            if ($exceptionsResult->isInvalid()) {
                return $exceptionsResult;
            }

            if ($this->isSignificantDomainToken()) {
                $lastNonFWS = $this->lexer->current;
            }

            $this->lexer->moveNext();
        } while ($this->lexer->current->type !== EmailLexer::S_EMPTY);

        $this->lastNonFWS = $lastNonFWS;

        $labelCheck = $this->checkLabelLength(true);
        if ($labelCheck->isInvalid()) {
            return $labelCheck;
        }
        $this->addTLDWarnings($tldMissing);

        $this->domainPart = $domain;
        return $this->validEmail();
    }

    /**
     * @param Token<int, string> $lastNonFWS
     */
    private function checkPreCommentRules(Token $lastNonFWS): Result
    {
        $notAllowedChars = $this->checkNotAllowedChars($this->lexer->current);
        if ($notAllowedChars->isInvalid()) {
            return $notAllowedChars;
        }

        return $this->checkAfterAtToken($lastNonFWS);
    }

    /**
     * @param Token<int, string> $lastNonFWS
     */
    private function checkAfterAtToken(Token $lastNonFWS): Result
    {
        if ($lastNonFWS->type !== EmailLexer::S_AT) {
            return $this->validEmail();
        }

        $invalidTokens = $this->checkInvalidTokensAfterAT();
        if ($invalidTokens->isInvalid()) {
            return $invalidTokens;
        }

        if ($this->lexer->current->type === EmailLexer::S_AT) {
            return new InvalidEmail(new ConsecutiveAt(), $this->lexer->current->value);
        }

        if ($this->lexer->current->type === EmailLexer::S_OPENPARENTHESIS) {
            $this->warnings[DeprecatedComment::CODE] = new DeprecatedComment();
        }

        return $this->validEmail();
    }

    private function isCommentToken(): bool
    {
        return $this->lexer->current->type === EmailLexer::S_OPENPARENTHESIS
            || $this->lexer->current->type === EmailLexer::S_CLOSEPARENTHESIS;
    }

    /**
     * @param Token<int, string> $prev
     * @param Token<int, string> $lastNonFWS
     */
    private function checkDotAndHyphenRules(Token $prev, Token $lastNonFWS): Result
    {
        $dotsResult = $this->checkConsecutiveDots();
        if ($dotsResult->isInvalid()) {
            return $dotsResult;
        }

        if ($this->lexer->current->type === EmailLexer::S_DOT) {
            if ($lastNonFWS->type === EmailLexer::S_DOT) {
                return new InvalidEmail(new ConsecutiveDot(), $this->lexer->current->value);
            }
            if ($lastNonFWS->type === EmailLexer::S_HYPHEN) {
                return new InvalidEmail(new DomainHyphened('Hypen found near DOT'), $lastNonFWS->value);
            }
        }

        if (
            $this->lexer->current->type === EmailLexer::S_HYPHEN
            && FoldingWhiteSpace::isFWSType($prev->type)
        ) {
            if ($lastNonFWS->type === EmailLexer::S_DOT) {
                return new InvalidEmail(new DomainHyphened('Hypen found near DOT'), $this->lexer->current->value);
            }
            if ($lastNonFWS->type !== EmailLexer::S_AT) {
                return new InvalidEmail(new AtextAfterCFWS(), $prev->value);
            }
        }

        return $this->validEmail();
    }

    /**
     * @param Token<int, string> $lastNonFWS
     */
    private function parseDomainLiteralSection(Token $lastNonFWS, bool $tldMissing): Result
    {
        if ($lastNonFWS->type !== EmailLexer::S_AT) {
            return new InvalidEmail(new ExpectingATEXT('OPENBRACKET not after AT'), $this->lexer->current->value);
        }

        $literalResult = $this->parseDomainLiteral();

        $this->addTLDWarnings($tldMissing);
        if ($literalResult->isInvalid()) {
            return $literalResult;
        }

        $this->lastNonFWS = $this->lexer->current;
        $this->lexer->moveNext();
        $trailingFwsResult = $this->consumeTrailingDomainLiteralFWS();
        if ($trailingFwsResult->isInvalid()) {
            return $trailingFwsResult;
        }

        if (!$this->lexer->current->isA(EmailLexer::S_EMPTY)) {
            return new InvalidEmail(
                new ExpectingATEXT('Unexpected data after domain literal'),
                $this->lexer->current->value
            );
        }

        return $literalResult;
    }

    private function consumeTrailingDomainLiteralFWS(): Result
    {
        if (!$this->allowsFWS()) {
            return $this->validEmail();
        }

        while (FoldingWhiteSpace::isFWSType($this->lexer->current->type)) {
            $fwsResult = $this->parseDomainFWS(false);
            if ($fwsResult->isInvalid()) {
                return $fwsResult;
            }
            $this->lexer->moveNext();
        }

        return $this->validEmail();
    }

    /**
     * @param Token<int, string> $lastNonFWS
     */
    private function checkLabelAndDomainFWS(Token $lastNonFWS): Result
    {
        $labelCheck = $this->checkLabelLength();
        if ($labelCheck->isInvalid()) {
            return $labelCheck;
        }

        $allowAtextAfterFWS = $this->allowsFWS()
            && ($lastNonFWS->type === EmailLexer::S_AT || $lastNonFWS->type === EmailLexer::S_DOT);

        return $this->parseDomainFWS($allowAtextAfterFWS);
    }

    /**
     * @param Token<int, string> $lastNonFWS
     */
    private function isTldToken(Token $lastNonFWS): bool
    {
        return ($this->lexer->current->type === EmailLexer::S_DOT && $this->lexer->isNextToken(EmailLexer::GENERIC))
            || ($lastNonFWS->type === EmailLexer::S_DOT && $this->lexer->current->type === EmailLexer::GENERIC);
    }

    private function isSignificantDomainToken(): bool
    {
        return !FoldingWhiteSpace::isFWSType($this->lexer->current->type)
            && $this->lexer->current->type !== EmailLexer::S_CLOSEPARENTHESIS;
    }

    private function parseDomainFWS(bool $allowAtextAfterFWS): Result
    {
        if (!FoldingWhiteSpace::isFWSType($this->lexer->current->type)) {
            return $this->validEmail();
        }

        $foldingWS = new FoldingWhiteSpace($this->lexer, $allowAtextAfterFWS);
        $resultFWS = $foldingWS->parse();
        if ($resultFWS->isValid()) {
            $this->addWarnings($foldingWS->getWarnings());
        }

        return $resultFWS;
    }

    /**
     * @param Warning[] $warnings
     */
    private function addWarnings(array $warnings): void
    {
        foreach ($warnings as $warning) {
            $this->warnings[(int) $warning::CODE] = $warning;
        }
    }

     /**
     * @param Token<int, string> $token
     *
     * @return Result
     */
    private function checkNotAllowedChars(Token $token): Result
    {
        if (isset(self::NOT_ALLOWED_CHARS[$token->type])) {
            return new InvalidEmail(new CharNotAllowed(), $token->value);
        }
        return $this->validEmail();
    }

    /**
     * @return Result
     */
    protected function parseDomainLiteral(): Result
    {
        try {
            $this->lexer->find(EmailLexer::S_CLOSEBRACKET);
        } catch (\RuntimeException $e) {
            return new InvalidEmail(new ExpectingDomainLiteralClose(), $this->lexer->current->value);
        }

        $domainLiteralParser = new DomainLiteralParser($this->lexer);
        $result = $domainLiteralParser->parse();
        $this->addWarnings($domainLiteralParser->getWarnings());
        return $result;
    }

    /**
     * @param Token<int, string> $prev
     * @param bool $hasComments
     *
     * @return Result
     */
    protected function checkDomainPartExceptions(Token $prev, bool $hasComments): Result
    {
        if ($this->lexer->current->type === EmailLexer::S_OPENBRACKET && $prev->type !== EmailLexer::S_AT) {
            return new InvalidEmail(new ExpectingATEXT('OPENBRACKET not after AT'), $this->lexer->current->value);
        }

        if ($this->lexer->current->type === EmailLexer::S_HYPHEN && $this->lexer->isNextToken(EmailLexer::S_DOT)) {
            return new InvalidEmail(new DomainHyphened('Hypen found near DOT'), $this->lexer->current->value);
        }

        if (
            $this->lexer->current->type === EmailLexer::S_BACKSLASH
            && $this->lexer->isNextToken(EmailLexer::GENERIC)
        ) {
            return new InvalidEmail(new ExpectingATEXT('Escaping following "ATOM"'), $this->lexer->current->value);
        }

        return $this->validateTokens($hasComments);
    }

    protected function validateTokens(bool $hasComments): Result
    {
        $validDomainTokens = $hasComments ? self::VALID_DOMAIN_TOKENS_WITH_COMMENTS : self::VALID_DOMAIN_TOKENS;

        if (!isset($validDomainTokens[$this->lexer->current->type])) {
            return new InvalidEmail(new ExpectingATEXT('Invalid token in domain: ' . $this->lexer->current->value), $this->lexer->current->value);
        }

        return $this->validEmail();
    }

    private function checkLabelLength(bool $isEndOfDomain = false): Result
    {
        if ($this->lexer->current->type === EmailLexer::S_DOT || $isEndOfDomain) {
            if ($this->isLabelTooLong($this->label)) {
                return new InvalidEmail(new LabelTooLong(), $this->lexer->current->value);
            }
            $this->label = '';
        } elseif (
            !FoldingWhiteSpace::isFWSType($this->lexer->current->type)
            && $this->lexer->current->type !== EmailLexer::S_CLOSEPARENTHESIS
        ) {
            $this->label .= $this->lexer->current->value;
        }
        return $this->validEmail();
    }


    private function isLabelTooLong(string $label): bool
    {
        if (preg_match('/[^\x00-\x7F]/', $label)) {
            idn_to_ascii($label, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46, $idnaInfo);
            /** @psalm-var array{errors: int, ...} $idnaInfo */
            return (bool) ($idnaInfo['errors'] & IDNA_ERROR_LABEL_TOO_LONG);
        }
        return strlen($label) > self::LABEL_MAX_LENGTH;
    }

    private function addTLDWarnings(bool $isTLDMissing): void
    {
        if ($isTLDMissing) {
            $this->warnings[TLD::CODE] = new TLD();
        }
    }

    public function domainPart(): string
    {
        return $this->domainPart;
    }
}
