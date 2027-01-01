<?php

/**
 * @file
 * Lists the PHP state that a reset of the services cannot reach.
 *
 * Usage: ddev exec php .ddev/frankenphp/statics.php [--vendor] [--json]
 * - --vendor: Read the packages in vendor/ that Drupal needs without its
 *   development tools, and not core, modules and themes.
 * - --json: Print every finding, and not a table.
 *
 * It lists static variables in functions, static properties, calls of
 * drupal_static(), global variables, closures that capture a reference, and
 * calls that change PHP for the whole process. PHP-Parser finds them. A second
 * count of the static variables with PHP's own tokenizer has to agree.
 *
 * This only reads code. It cannot say which values depend on a visitor.
 */

declare(strict_types=1);

use PhpParser\Error;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\List_;
use PhpParser\Node\Expr\PostDec;
use PhpParser\Node\Expr\PostInc;
use PhpParser\Node\Expr\PreDec;
use PhpParser\Node\Expr\PreInc;
use PhpParser\Node\Expr\StaticPropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Global_;
use PhpParser\Node\Stmt\Property;
use PhpParser\Node\Stmt\Static_;
use PhpParser\Node\Stmt\Unset_;
use PhpParser\Node\VarLikeIdentifier;
use PhpParser\ParserFactory;

if (PHP_SAPI !== 'cli') {
  exit(1);
}
$root = dirname(__DIR__, 2);
require "$root/web/autoload.php";

// Functions with an effect that lasts longer than the request in a worker.
const PROCESS = [
  'assert_options', 'bcscale', 'chdir', 'class_alias', 'date_default_timezone_set', 'define', 'error_reporting',
  'gc_disable', 'gc_enable', 'ignore_user_abort', 'ini_set', 'libxml_set_external_entity_loader',
  'libxml_set_streams_context', 'libxml_use_internal_errors', 'locale_set_default', 'mb_http_output',
  'mb_internal_encoding', 'mb_language', 'mb_regex_encoding', 'mb_substitute_character', 'mt_srand', 'ob_start',
  'putenv', 'register_shutdown_function', 'restore_error_handler', 'restore_exception_handler', 'session_cache_limiter',
  'session_name', 'session_set_save_handler', 'set_error_handler', 'set_exception_handler', 'set_time_limit', 'setlocale',
  'spl_autoload_register', 'srand', 'stream_context_set_default', 'stream_wrapper_register', 'stream_wrapper_unregister',
  'umask',
];

// Tokens between "static" and the name of a property.
const TYPES = [
  T_STRING, T_ARRAY, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_PUBLIC, T_PROTECTED, T_PRIVATE,
  T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG, '?', '|', '(', ')',
];

$visitor = new class() extends NodeVisitorAbstract {

  /**
   * The findings.
   */
  public array $found = [];

  /**
   * The places that write to a static property, keyed by its name.
   */
  public array $writes = [];

  /**
   * The current file.
   */
  public string $file = '';

  /**
   * The names of the surrounding classes and functions.
   */
  private array $scope = [];

  /**
   * {@inheritdoc}
   */
  public function enterNode(Node $node): null {
    if ($node instanceof ClassLike || $node instanceof FunctionLike) {
      $this->scope[] = isset($node->name) ? $node->name->toString() : ($node instanceof FunctionLike ? '{closure}' : '{class}');
    }
    $name = $node instanceof FuncCall && $node->name instanceof Name ? strtolower($node->name->getLast()) : '';
    if ($node instanceof Static_) {
      foreach ($node->vars as $var) {
        $this->add('variable', $node, '$' . $var->var->name);
      }
    }
    elseif ($node instanceof Property && $node->isStatic()) {
      foreach ($node->props as $property) {
        $this->add('property', $node, '$' . $property->name);
      }
    }
    elseif ($name === 'drupal_static') {
      $this->add('drupal_static', $node, '');
    }
    elseif (in_array($name, PROCESS)) {
      $this->add('process', $node, $name);
    }
    elseif ($node instanceof Global_) {
      foreach ($node->vars as $var) {
        $this->add('global', $node, '$' . (is_string($var->name) ? $var->name : '?'));
      }
    }
    elseif ($node instanceof ArrayDimFetch && $node->var instanceof Variable && $node->var->name === 'GLOBALS') {
      $this->add('global', $node, $node->dim instanceof String_ ? '$' . $node->dim->value : '$?');
    }
    elseif ($node instanceof Closure) {
      foreach ($node->uses as $use) {
        if ($use->byRef) {
          $this->add('reference', $node, '$' . $use->var->name);
        }
      }
    }
    $targets = match (TRUE) {
      $node instanceof AssignRef => [$node->var, $node->expr],
      $node instanceof Assign, $node instanceof AssignOp, $node instanceof PreInc, $node instanceof PostInc, $node instanceof PreDec, $node instanceof PostDec => [$node->var],
      $node instanceof Unset_ => $node->vars,
      // A function may take its argument by reference, as sort() does.
      $node instanceof FuncCall && !$node->isFirstClassCallable() && preg_match('/sort$|^(array_(push|pop|shift|unshift|splice|walk)|preg_match(_all)?|reset|end|next)$/', $name) => array_column($node->args, 'value'),
      default => [],
    };
    while ($targets) {
      $target = array_shift($targets);
      if ($target instanceof List_ || $target instanceof Array_) {
        array_push($targets, ...array_column(array_filter($target->items), 'value'));
        continue;
      }
      while ($target instanceof ArrayDimFetch) {
        $target = $target->var;
      }
      if ($target instanceof StaticPropertyFetch && $target->name instanceof VarLikeIdentifier) {
        $this->writes['$' . $target->name][] = $this->file . ':' . $node->getStartLine();
      }
    }
    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function leaveNode(Node $node): null {
    if ($node instanceof ClassLike || $node instanceof FunctionLike) {
      array_pop($this->scope);
    }
    return NULL;
  }

  /**
   * Adds a finding.
   */
  private function add(string $kind, Node $node, string $name): void {
    $this->found[] = [
      'kind' => $kind,
      'place' => $this->file . ':' . $node->getStartLine(),
      'scope' => implode('::', $this->scope),
      'name' => $name,
    ];
  }

};

$vendor = in_array('--vendor', $argv);
$directories = ["$root/web"];
if ($vendor) {
  // The lock file separates the development tools from the other packages.
  $lock = json_decode(file_get_contents("$root/web/composer.lock"), TRUE);
  $directories = array_filter(array_map(fn (array $package) => "$root/web/vendor/{$package['name']}", $lock['packages']), is_dir(...));
}
$excluded = $vendor ? '@/(tests?|Tests?)(/|$)@' : '@/(node_modules|tests|Tests)(/|$)|^' . preg_quote($root, '@') . '/web/(vendor|core/(assets|scripts)|sites/[^/]+/files|sites/simpletest)(/|$)@';
$parser = (new ParserFactory())->createForHostVersion();
$files = $tokens = 0;
$errors = [];
foreach ($directories as $directory) {
  $filter = new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), fn ($file) => !preg_match($excluded, $file->getPathname()));
  foreach (new RecursiveIteratorIterator($filter) as $file) {
    if (!preg_match('/\.(php|module|inc|install|theme|engine|profile)$/', $file->getFilename())) {
      continue;
    }
    $files++;
    $code = file_get_contents($file->getPathname());
    $visitor->file = substr($file->getPathname(), strlen($vendor ? "$root/web/vendor/" : "$root/web/"));
    try {
      $traverser = new NodeTraverser($visitor);
      $traverser->traverse($parser->parse($code));
    }
    catch (Error $e) {
      $errors[] = $visitor->file . ': ' . $e->getMessage();
      continue;
    }
    // Count "static $name" again, without the parser. A property has another
    // modifier or a class around it, and a variable has a function.
    $tokens += count_static_tokens($code);
  }
}

/**
 * Counts the static declarations of variables and properties in PHP code.
 */
function count_static_tokens(string $code): int {
  $count = 0;
  $tokens = array_values(array_filter(PhpToken::tokenize($code), fn (PhpToken $token) => !$token->isIgnorable()));
  foreach ($tokens as $i => $token) {
    if (!$token->is(T_STATIC) || $tokens[$i + 1]->is([T_DOUBLE_COLON, T_FUNCTION, T_FN])) {
      continue;
    }
    // Skip a type and other modifiers up to the variable.
    for ($j = $i + 1; $tokens[$j]->is(TYPES); $j++);
    if (!$tokens[$j]->is(T_VARIABLE) || ($i && $tokens[$i - 1]->is(['|', T_NEW, T_INSTANCEOF]))) {
      continue;
    }
    // Count the names of a list such as "static $a = [1, 2], $b;".
    $count++;
    for ($depth = 0; !$tokens[$j]->is(';') || $depth; $j++) {
      $depth += $tokens[$j]->is(['(', '[', '{']) <=> $tokens[$j]->is([')', ']', '}']);
      $count += (int) (!$depth && $tokens[$j]->is(',') && $tokens[$j + 1]->is(T_VARIABLE));
    }
  }
  return $count;
}

$found = $visitor->found;
foreach ($found as &$item) {
  if ($item['kind'] === 'property') {
    // Two classes can have a property of the same name, so this lists too much.
    $item['writes'] = $visitor->writes[$item['name']] ?? [];
  }
}
unset($item);
$kinds = array_count_values(array_column($found, 'kind'));
$parsed = ($kinds['variable'] ?? 0) + ($kinds['property'] ?? 0);
if (in_array('--json', $argv)) {
  echo json_encode($found, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
}
else {
  echo "$files files\n";
  foreach ($kinds as $kind => $count) {
    printf("%5d %s\n", $count, $kind);
  }
  printf("%5d properties that no code writes to\n", count(array_filter($found, fn (array $item) => isset($item['writes']) && !$item['writes'])));
  echo "Static declarations: $parsed from the parser, $tokens from the tokenizer\n";
}
array_map(fn (string $error) => fwrite(STDERR, "Cannot read $error\n"), $errors);
exit($errors || $parsed !== $tokens ? 1 : 0);
