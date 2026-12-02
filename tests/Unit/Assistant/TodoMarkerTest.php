<?php

declare(strict_types=1);

namespace Tests\Unit\Assistant;

use App\Assistant\TodoMarker;
use PHPUnit\Framework\TestCase;

final class TodoMarkerTest extends TestCase
{
    public function testTakesTheRequestFromTheLastLine(): void
    {
        $this->assertSame(["Sure.\nWill do.", 'Fix the label.', false], TodoMarker::split("Sure.\nWill do.\nADD TO-DO: Fix the label.\n\n"));
        $this->assertSame(['', 'Fix the label.', false], TodoMarker::split('ADD TO-DO: Fix the label.'));
        $this->assertSame(['Ok.', 'Fix it.', false], TodoMarker::split("Ok.\r\n  ADD TO-DO:Fix it.  "));
    }

    public function testAnythingElseIsJustWhatIsSaid(): void
    {
        $this->assertSame(['Hello.', null, false], TodoMarker::split("  Hello.\n"));
        $this->assertSame(["ADD TO-DO: Fix it.\nBut not now.", null, false], TodoMarker::split("ADD TO-DO: Fix it.\nBut not now."));
        $this->assertSame(['I wrote add to-do: once.', null, false], TodoMarker::split('I wrote add to-do: once.'));
        $this->assertSame(['', null, false], TodoMarker::split(''));
    }

    public function testAMarkerWithNoRequestFilesNothing(): void
    {
        $this->assertSame(['Ok.', null, false], TodoMarker::split("Ok.\nADD TO-DO:   "));
    }

    public function testAReviewMarkIsTakenOffTheRequest(): void
    {
        $this->assertSame(['On it.', 'Add a new pack type.', true], TodoMarker::split("On it.\nADD TO-DO: [review] Add a new pack type."));
        $this->assertSame(['On it.', 'Add it.', true], TodoMarker::split("On it.\nADD TO-DO: [REVIEW]Add it."));
        // A mark and nothing else asks for nothing.
        $this->assertSame(['On it.', null, false], TodoMarker::split("On it.\nADD TO-DO: [review]"));
        // Not at the start of the request: just words in it.
        $this->assertSame(['On it.', 'Fix the [review] page.', false], TodoMarker::split("On it.\nADD TO-DO: Fix the [review] page."));
    }

    public function testTwoRequestsAreTheSameWhenOnlyTheCaseAndSpacesDiffer(): void
    {
        $this->assertSame(TodoMarker::key('Fix the  label.'), TodoMarker::key("  fix THE\nlabel. "));
        $this->assertNotSame(TodoMarker::key('Fix the label.'), TodoMarker::key('Fix the other label.'));
    }
}
