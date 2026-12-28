<?php

namespace Egulias\EmailValidator\Parser\CommentStrategy;

use Egulias\EmailValidator\EmailLexer;
use Egulias\EmailValidator\Result\Result;
use Egulias\EmailValidator\Result\ValidEmail;
use Egulias\EmailValidator\Result\InvalidEmail;
use Egulias\EmailValidator\Result\Reason\ExpectingATEXT;

class DomainComment implements CommentStrategy
{
    private bool $hasNonCommentOutsideParenthesis = false;

    public function exitCondition(EmailLexer $lexer, int $openedParenthesis): bool
    {
        if (
            $openedParenthesis === 0 &&
            $lexer->current->type !== EmailLexer::S_CLOSEPARENTHESIS
        ) {
            $this->hasNonCommentOutsideParenthesis = true;
        }

        return !(
            $openedParenthesis === 0 &&
            $lexer->isNextTokenAny([EmailLexer::S_DOT, EmailLexer::S_OPENBRACKET])
        );
    }

    public function endOfLoopValidations(EmailLexer $lexer): Result
    {
        $hasNonCommentOutsideParenthesis = $this->hasNonCommentOutsideParenthesis;
        $this->hasNonCommentOutsideParenthesis = false;

        //test for end of string
        if (!$lexer->isNextTokenAny([EmailLexer::S_DOT, EmailLexer::S_OPENBRACKET])) {
            return new InvalidEmail(new ExpectingATEXT('DOT not found near CLOSEPARENTHESIS'), $lexer->current->value);
        }

        if ($lexer->isNextToken(EmailLexer::S_OPENBRACKET) && $hasNonCommentOutsideParenthesis) {
            return new InvalidEmail(new ExpectingATEXT('OPENBRACKET not after AT'), $lexer->current->value);
        }

        //add warning
        //Address is valid within the message but cannot be used unmodified for the envelope
        return new ValidEmail();
    }

    public function getWarnings(): array
    {
        return [];
    }
}
