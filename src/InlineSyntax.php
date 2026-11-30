<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient;

enum InlineSyntax: string
{
    case Markdown = 'markdown';
    case Mrkdwn = 'mrkdwn';
}
