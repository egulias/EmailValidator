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

        $lastNonFWS = $this->lexer->getPrevious();

        while ($this->lexer->current->type !== EmailLexer::S_AT && $this->lexer->current->type !== EmailLexer::S_EMPTY) {
            if ($this->hasDotAtStart($lastNonFWS)) {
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

            if (
                $this->lexer->current->type === EmailLexer::S_DOT
                && ($this->lexer->isNextToken(EmailLexer::S_DOT) || $lastNonFWS->type === EmailLexer::S_DOT)
            ) {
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

            $resultFWS = $this->parseLocalFWS($lastNonFWS);
            if ($resultFWS->isInvalid()) {
                return $resultFWS;
            }

            $this->lexer->moveNext();
        }

        if ($this->lexer->current->type === EmailLexer::S_AT && $lastNonFWS->type === EmailLexer::S_DOT) {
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

    /**
     * @param Token<int, string> $lastNonFWS
     */
    private function parseLocalFWS(Token &$lastNonFWS): Result
    {
        // quoted-pair = "\" (VCHAR / WSP), so a line break can not be escaped
        if (
            $this->escaped()
            && in_array($this->lexer->current->type, [EmailLexer::S_CR, EmailLexer::S_LF, EmailLexer::CRLF], true)
        ) {
            return new InvalidEmail(new ExpectingATEXT('Found line break after escaping'), $this->lexer->current->value);
        }

        if (!FoldingWhiteSpace::isFWSType($this->lexer->current->type) || $this->escaped()) {
            $lastNonFWS = $this->lexer->current;
            return $this->validEmail();
        }

        $foldingWS = new FoldingWhiteSpace($this->lexer);
        $allowAtextAfterFWS = $lastNonFWS->type === EmailLexer::S_EMPTY
            || $lastNonFWS->type === EmailLexer::S_DOT
            || $lastNonFWS->type === EmailLexer::S_AT;
        $resultFWS = $foldingWS->parse($allowAtextAfterFWS);
        if ($resultFWS->isValid()) {
            $warnings = $foldingWS->getWarnings();
            if ($warnings !== []) {
                $this->warnings = [...$this->warnings, ...$warnings];
            }
        }
        return $resultFWS;
    }

    /**
     * @param Token<int, string> $lastNonFWS
     */
    private function hasDotAtStart(Token $lastNonFWS): bool
    {
        return $this->lexer->current->type === EmailLexer::S_DOT && $lastNonFWS->type === EmailLexer::S_EMPTY;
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
