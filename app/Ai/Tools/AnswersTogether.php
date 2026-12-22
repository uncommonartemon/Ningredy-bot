<?php

namespace App\Ai\Tools;

use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

/**
 * A tool whose calls of one step can be carried out at once. A model asks for several in one step, and the loop answers them
 * one after another; it shows the tool all of them before it runs the first, and `handle()` then finds its answer ready.
 */
interface AnswersTogether extends Tool
{
    /** @param  list<Request>  $requests  this tool's calls of one step, in their order */
    public function prepare(array $requests): void;
}
