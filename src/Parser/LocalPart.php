<?php

namespace Egulias\EmailValidator\Parser;

use Doctrine\Common\Lexer\Token;
use Egulias\EmailValidator\EmailLexer;
use Egulias\EmailValidator\Result\Result;
use Egulias\EmailValidator\Result\InvalidEmail;
use Egulias\EmailValidator\Warning\LocalTooLong;
use Egulias\EmailValidator\Result\Reason\DotAtEnd;
use Egulias\EmailValidator\Result\Reason\DotAtStart;
use Egulias\EmailValidator\Result\Reason\ConsecutiveDot;
use Egulias\EmailValidator\Result\Reason\ExpectingATEXT;
use Egulias\EmailValidator\Parser\CommentStrategy\LocalComment;

class LocalPart extends PartParser
{
    public const INVALID_TOKENS = [
        EmailLexer::S_COMMA => EmailLexer::S_COMMA,
        EmailLexer::S_CLOSEBRACKET => EmailLexer::S_CLOSEBRACKET,
        EmailLexer::S_OPENBRACKET => EmailLexer::S_OPENBRACKET,
        EmailLexer::S_GREATERTHAN => EmailLexer::S_GREATERTHAN,
        EmailLexer::S_LOWERTHAN => EmailLexer::S_LOWERTHAN,
        EmailLexer::S_COLON => EmailLexer::S_COLON,
        EmailLexer::S_SEMICOLON => EmailLexer::S_SEMICOLON,
        EmailLexer::INVALID => EmailLexer::INVALID
    ];

    /**
     * @var string
     */
    private $localPart = '';


    public function parse(): Result
    {
        $this->lexer->clearRecorded();
        $this->lexer->startRecording();

<<<<<<< HEAD
        while ($this->lexer->current->type !== EmailLexer::S_AT && $this->lexer->current->type !== EmailLexer::S_EMPTY) {
            if ($this->hasDotAtStart()) {
=======
        $lastNonFWS = $this->lexer->getPrevious();

        while (!$this->lexer->current->isA(EmailLexer::S_AT) && !$this->lexer->current->isA(EmailLexer::S_EMPTY)) {
            if ($this->hasDotAtStart($lastNonFWS)) {
>>>>>>> 7ea727b (Fix RFC 5322 local-part FWS and domain-literal leading CFWS parsing)
                return new InvalidEmail(new DotAtStart(), $this->lexer->current->value);
            }

            if ($this->lexer->current->type === EmailLexer::S_DQUOTE) {
                $dquoteParsingResult = $this->parseDoubleQuote();

                //Invalid double quote parsing
                if ($dquoteParsingResult->isInvalid()) {
                    return $dquoteParsingResult;
                }
            }

            if (
                $this->lexer->current->type === EmailLexer::S_OPENPARENTHESIS ||
                $this->lexer->current->type === EmailLexer::S_CLOSEPARENTHESIS
            ) {
                $commentsResult = $this->parseComments();

                //Invalid comment parsing
                if ($commentsResult->isInvalid()) {
                    return $commentsResult;
                }
            }

<<<<<<< HEAD
            if ($this->lexer->current->type === EmailLexer::S_DOT && $this->lexer->isNextToken(EmailLexer::S_DOT)) {
=======
            if (
                $this->lexer->current->isA(EmailLexer::S_DOT)
                && ($this->lexer->isNextToken(EmailLexer::S_DOT) || $lastNonFWS->isA(EmailLexer::S_DOT))
            ) {
>>>>>>> 7ea727b (Fix RFC 5322 local-part FWS and domain-literal leading CFWS parsing)
                return new InvalidEmail(new ConsecutiveDot(), $this->lexer->current->value);
            }

            if (
                $this->lexer->current->type === EmailLexer::S_DOT &&
                $this->lexer->isNextToken(EmailLexer::S_AT)
            ) {
                return new InvalidEmail(new DotAtEnd(), $this->lexer->current->value);
            }

            $resultEscaping = $this->validateEscaping();
            if ($resultEscaping->isInvalid()) {
                return $resultEscaping;
            }

            $resultToken = $this->validateTokens(false);
            if ($resultToken->isInvalid()) {
                return $resultToken;
            }

<<<<<<< HEAD
            $resultFWS = $this->parseFWS();
=======
            $allowAtextAfterFWS = $lastNonFWS->isA(EmailLexer::S_EMPTY)
                || $lastNonFWS->isA(EmailLexer::S_DOT)
                || $lastNonFWS->isA(EmailLexer::S_AT);

            $foldingWS = new FoldingWhiteSpace($this->lexer);
            $resultFWS = $this->parseLocalFWS($foldingWS, $allowAtextAfterFWS);
>>>>>>> 7ea727b (Fix RFC 5322 local-part FWS and domain-literal leading CFWS parsing)
            if ($resultFWS->isInvalid()) {
                return $resultFWS;
            }

            if (!$foldingWS->isFWS()) {
                $lastNonFWS = $this->lexer->current;
            }

            $this->lexer->moveNext();
        }

        if ($this->lexer->current->isA(EmailLexer::S_AT) && $lastNonFWS->isA(EmailLexer::S_DOT)) {
            return new InvalidEmail(new DotAtEnd(), $lastNonFWS->value);
        }

        $this->lexer->stopRecording();
        $this->localPart = rtrim($this->lexer->getAccumulatedValues(), '@');
        if (strlen($this->localPart) > LocalTooLong::LOCAL_PART_LENGTH) {
            $this->warnings[LocalTooLong::CODE] = new LocalTooLong();
        }

        return $this->validEmail();
    }

    protected function validateTokens(bool $hasComments): Result
    {
        if (isset(self::INVALID_TOKENS[$this->lexer->current->type])) {
            return new InvalidEmail(new ExpectingATEXT('Invalid token found'), $this->lexer->current->value);
        }
        return $this->validEmail();
    }

    public function localPart(): string
    {
        return $this->localPart;
    }

<<<<<<< HEAD
    private function hasDotAtStart(): bool
    {
        return $this->lexer->current->type === EmailLexer::S_DOT && $this->lexer->getPrevious()->type === EmailLexer::S_EMPTY;
=======
    private function parseLocalFWS(FoldingWhiteSpace $foldingWS, bool $allowAtextAfterFWS): Result
    {
        $resultFWS = $foldingWS->parse($allowAtextAfterFWS);
        if ($resultFWS->isValid()) {
            $this->warnings = [...$this->warnings, ...$foldingWS->getWarnings()];
        }
        return $resultFWS;
    }

    /**
     * @param Token<int, string> $lastNonFWS
     */
    private function hasDotAtStart(Token $lastNonFWS): bool
    {
        return $this->lexer->current->isA(EmailLexer::S_DOT) && $lastNonFWS->isA(EmailLexer::S_EMPTY);
>>>>>>> 7ea727b (Fix RFC 5322 local-part FWS and domain-literal leading CFWS parsing)
    }

    private function parseDoubleQuote(): Result
    {
        $dquoteParser = new DoubleQuote($this->lexer);
        $parseAgain = $dquoteParser->parse();
        $this->warnings = [...$this->warnings, ...$dquoteParser->getWarnings()];

        return $parseAgain;
    }

    protected function parseComments(): Result
    {
        $commentParser = new Comment($this->lexer, new LocalComment());
        $result = $commentParser->parse();
        $this->warnings = [...$this->warnings, ...$commentParser->getWarnings()];

        return $result;
    }

    private function validateEscaping(): Result
    {
        //Backslash found
        if ($this->lexer->current->type !== EmailLexer::S_BACKSLASH) {
            return $this->validEmail();
        }

        if ($this->lexer->isNextToken(EmailLexer::GENERIC)) {
            return new InvalidEmail(new ExpectingATEXT('Found ATOM after escaping'), $this->lexer->current->value);
        }

        return $this->validEmail();
    }
}
