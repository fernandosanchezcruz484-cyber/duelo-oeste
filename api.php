<?php
/*
 * Duelo del Oeste — servidor multijugador.
 * No usa base de datos: cada sala es un archivo JSON en datos/salas/.
 * Acciones (parámetro "a"): ping, create, join, state, start, again, play, draw, pass, nudge, leave.
 */
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }

define('DATA', __DIR__ . '/datos/salas');
define('TURN_WAIT', 45);          // segundos antes de poder saltar a alguien que no juega
define('ROOM_TTL', 24 * 3600);    // las salas se borran después de un día sin uso

class GameError extends Exception {}
function err($m) { throw new GameError($m); }
function out($a, $code = 200) { http_response_code($code); echo json_encode($a, JSON_UNESCAPED_UNICODE); exit; }
function fail($m, $code = 400) { out(['error' => $m], $code); }

/* ---------------- reglas (iguales a las del juego en el navegador) ---------------- */
function cards() {
  static $C = null; if ($C !== null) return $C; $C = [];
  for ($c = 0; $c < 4; $c++) for ($n = 1; $n <= 9; $n++) for ($k = 0; $k < 2; $k++) $C[] = ['c' => $c, 't' => 'n', 'n' => $n];
  for ($c = 0; $c < 4; $c++) foreach (['d2', 'sk', 'rv'] as $t) for ($k = 0; $k < 2; $k++) $C[] = ['c' => $c, 't' => $t, 'n' => 0];
  for ($k = 0; $k < 4; $k++) $C[] = ['c' => 4, 't' => 'w', 'n' => 0];
  for ($k = 0; $k < 4; $k++) $C[] = ['c' => 4, 't' => 'w4', 'n' => 0];
  return $C;
}
function room($code) {
  return ['code' => $code, 'status' => 'lobby', 'players' => [], 'host' => 0, 'deck' => [], 'disc' => [], 'color' => 0,
    'turn' => 0, 'dir' => 1, 'pend' => 0, 'drew' => -1, 'winner' => -1, 'lastWinner' => -1, 'seq' => 0, 'ev' => [], 'round' => 0, 'tt' => time()];
}
function ev(&$S, $o) { $S['seq']++; $o['s'] = $S['seq']; $S['ev'][] = $o; if (count($S['ev']) > 60) $S['ev'] = array_slice($S['ev'], -60); }
function nxt($S, $i, $k = 1) { $N = count($S['players']); return ((($i + $S['dir'] * $k) % $N) + $N) % $N; }
function topCard($S) { $C = cards(); return $C[$S['disc'][count($S['disc']) - 1]]; }
function canPlay($S, $id) {
  $C = cards(); $c = $C[$id]; $t = topCard($S);
  if ($S['pend'] > 0) { if ($t['t'] === 'd2') return $c['t'] === 'd2' || $c['t'] === 'w4'; return $c['t'] === 'w4'; }
  if ($c['c'] === 4 || $c['c'] === $S['color']) return true;
  if ($c['t'] !== 'n') return $c['t'] === $t['t'];
  return $t['t'] === 'n' && $c['n'] === $t['n'];
}
function give(&$S, $p, $n) {
  $g = 0;
  for ($i = 0; $i < $n; $i++) {
    if (!count($S['deck'])) {
      if (count($S['disc']) <= 1) break;
      $top = array_pop($S['disc']); $S['deck'] = $S['disc']; shuffle($S['deck']); $S['disc'] = [$top]; ev($S, ['k' => 'shuf']);
    }
    $S['players'][$p]['hand'][] = array_pop($S['deck']); $g++;
  }
  if (count($S['players'][$p]['hand']) > 1) $S['players'][$p]['ult'] = 0;
  return $g;
}
function endTurn(&$S) { $S['tt'] = time(); ev($S, ['k' => 'turn', 'p' => $S['turn'], 'pend' => $S['pend']]); }
function startGame(&$S) {
  if (count($S['players']) < 2) err('Se necesitan al menos 2 jugadores');
  $C = cards(); $S['round']++;
  $d = range(0, count($C) - 1); shuffle($d); $S['deck'] = $d; $S['disc'] = [];
  foreach ($S['players'] as &$P) { $P['hand'] = array_splice($S['deck'], -7); $P['deal'] = $P['hand']; $P['ult'] = 0; }
  unset($P);
  $top = 0;
  foreach ($S['deck'] as $i => $id) { if ($C[$id]['t'] === 'n') { $top = $id; array_splice($S['deck'], $i, 1); break; } }
  $S['disc'][] = $top; $S['color'] = $C[$top]['c']; $S['dir'] = 1; $S['pend'] = 0; $S['drew'] = -1; $S['winner'] = -1; $S['status'] = 'play';
  $N = count($S['players']);
  $S['turn'] = ($S['lastWinner'] >= 0 && $S['lastWinner'] < $N) ? $S['lastWinner'] : random_int(0, $N - 1);
  ev($S, ['k' => 'start', 'top' => $top, 'turn' => $S['turn']]);
  endTurn($S);
}
function chk($S, $p) { if ($S['status'] !== 'play') err('La partida no está en juego'); if ($S['turn'] !== $p) err('No es tu turno'); }
function play(&$S, $p, $id, $col, $ult) {
  chk($S, $p); $C = cards();
  if (!isset($C[$id])) err('Carta inválida');
  $i = array_search($id, $S['players'][$p]['hand'], true);
  if ($i === false) err('Esa carta no la tienes');
  if ($S['drew'] >= 0 && $id !== $S['drew']) err('Solo puedes tirar la carta que robaste');
  if (!canPlay($S, $id)) err('Esa carta no combina');
  $c = $C[$id];
  if ($c['c'] === 4) { $col = (int)$col; if ($col < 0 || $col > 3) err('Elige un personaje'); }
  array_splice($S['players'][$p]['hand'], $i, 1);
  $S['disc'][] = $id; $S['color'] = $c['c'] < 4 ? $c['c'] : $col; $S['drew'] = -1;
  $N = count($S['players']); $tg = -1; $steps = 1;
  if ($c['t'] === 'd2') { $S['pend'] += 2; $tg = nxt($S, $p); }
  elseif ($c['t'] === 'w4') { $S['pend'] += 4; $tg = nxt($S, $p); }
  elseif ($c['t'] === 'sk') { $tg = nxt($S, $p); $steps = 2; }
  elseif ($c['t'] === 'rv') { if ($N === 2) { $tg = nxt($S, $p); $steps = 2; } else { $S['dir'] *= -1; } }
  ev($S, ['k' => 'play', 'p' => $p, 'id' => $id, 'col' => $S['color'], 'tg' => $tg, 'pend' => $S['pend']]);
  $n = count($S['players'][$p]['hand']);
  if ($n === 1) {
    if ($ult) { $S['players'][$p]['ult'] = 1; ev($S, ['k' => 'ult', 'p' => $p]); }
    else { $g = give($S, $p, 2); ev($S, ['k' => 'pen', 'p' => $p, 'n' => $g]); }
  }
  if (count($S['players'][$p]['hand']) === 0) {
    $S['status'] = 'end'; $S['winner'] = $p; $S['lastWinner'] = $p;
    $S['players'][$p]['wins'] = ($S['players'][$p]['wins'] ?? 0) + 1; $S['pend'] = 0;
    ev($S, ['k' => 'win', 'p' => $p]); return;
  }
  if ($steps === 2) ev($S, ['k' => 'skip', 'p' => $tg]);
  $S['turn'] = nxt($S, $p, $steps); endTurn($S);
}
function draw(&$S, $p) {
  chk($S, $p);
  if ($S['pend'] > 0) {
    $n = $S['pend']; $S['pend'] = 0; $g = give($S, $p, $n);
    ev($S, ['k' => 'hit', 'p' => $p, 'n' => $g]); $S['drew'] = -1; $S['turn'] = nxt($S, $p); endTurn($S); return;
  }
  if ($S['drew'] >= 0) err('Ya robaste: tira esa carta o pasa');
  $g = give($S, $p, 1); ev($S, ['k' => 'draw', 'p' => $p, 'n' => $g]);
  $h = $S['players'][$p]['hand'];
  if ($g && canPlay($S, $h[count($h) - 1])) { $S['drew'] = $h[count($h) - 1]; return; }
  ev($S, ['k' => 'pass', 'p' => $p]); $S['turn'] = nxt($S, $p); endTurn($S);
}
function pass(&$S, $p) {
  chk($S, $p); if ($S['drew'] < 0) err('Primero roba una carta');
  $S['drew'] = -1; ev($S, ['k' => 'pass', 'p' => $p]); $S['turn'] = nxt($S, $p); endTurn($S);
}
function view($S, $me) {
  $P = $S['players']; $n = count($S['disc']);
  return [
    'code' => $S['code'], 'status' => $S['status'], 'me' => $me, 'host' => $S['host'], 'seq' => $S['seq'], 'round' => $S['round'],
    'players' => array_map(function ($p) { return ['name' => $p['name'], 'n' => count($p['hand']), 'ult' => (int)($p['ult'] ?? 0), 'bot' => 0, 'wins' => (int)($p['wins'] ?? 0)]; }, $P),
    'hand' => $P[$me]['hand'] ?? [], 'deal' => $P[$me]['deal'] ?? [],
    'top' => $n ? $S['disc'][$n - 1] : -1, 'pile' => array_slice($S['disc'], -5), 'color' => $S['color'], 'turn' => $S['turn'],
    'dir' => $S['dir'], 'pend' => $S['pend'], 'drew' => $S['turn'] === $me ? $S['drew'] : -1, 'winner' => $S['winner'],
    'deck' => count($S['deck']), 'idle' => max(0, time() - ($S['tt'] ?? time())), 'ev' => array_slice($S['ev'], -40),
  ];
}

/* ---------------- salas ---------------- */
function roomFile($code) { return DATA . '/' . $code . '.json'; }
function validCode($c) { $c = strtoupper(trim((string)$c)); if (!preg_match('/^[A-Z2-9]{5}$/', $c)) fail('Código de sala inválido'); return $c; }
function cleanName($n) {
  $n = trim(preg_replace('/\s+/u', ' ', strip_tags((string)$n)));
  if ($n === '') $n = 'Forastero';
  return function_exists('mb_substr') ? mb_substr($n, 0, 16) : substr($n, 0, 16);
}
function token() { return bin2hex(random_bytes(12)); }
function who($S, $tok) {
  $tok = (string)$tok;
  if ($tok !== '') foreach ($S['players'] as $i => $P) if (hash_equals($P['tok'], $tok)) return $i;
  err('No estás en esta sala');
}
function cleanup() {
  foreach (glob(DATA . '/*.json') ?: [] as $f) if (@filemtime($f) < time() - ROOM_TTL) @unlink($f);
}
function locked($code, $fn) {
  $f = roomFile($code);
  if (!is_file($f)) fail('Esa sala no existe o ya se cerró', 404);
  $h = fopen($f, 'c+'); if (!$h) fail('No se pudo abrir la sala', 500);
  flock($h, LOCK_EX);
  $S = json_decode(stream_get_contents($h), true);
  if (!is_array($S)) { flock($h, LOCK_UN); fclose($h); fail('La sala está dañada', 500); }
  try { $changed = $fn($S); }
  catch (GameError $e) { flock($h, LOCK_UN); fclose($h); fail($e->getMessage(), 409); }
  if ($changed !== false) { ftruncate($h, 0); rewind($h); fwrite($h, json_encode($S, JSON_UNESCAPED_UNICODE)); fflush($h); }
  flock($h, LOCK_UN); fclose($h);
  return $S;
}
function readRoom($code) {
  $f = roomFile($code);
  if (!is_file($f)) fail('Esa sala no existe o ya se cerró', 404);
  $h = fopen($f, 'r'); flock($h, LOCK_SH); $S = json_decode(stream_get_contents($h), true); flock($h, LOCK_UN); fclose($h);
  if (!is_array($S)) fail('La sala está dañada', 500);
  return $S;
}

/* ---------------- entrada ---------------- */
if (!is_dir(DATA)) @mkdir(DATA, 0755, true);
$raw = file_get_contents('php://input');
$in = $raw ? (json_decode($raw, true) ?: []) : [];
$in = array_merge($_GET, $_POST, is_array($in) ? $in : []);
$a = (string)($in['a'] ?? '');

switch ($a) {
  case 'ping':
    out(['ok' => 1, 'v' => 1]);

  case 'create': {
    if (!is_writable(DATA)) fail('El servidor no puede guardar salas (revisa permisos de la carpeta datos)', 500);
    if (mt_rand(1, 10) === 1) cleanup();
    $abc = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789'; $h = null; $code = '';
    for ($try = 0; $try < 20 && !$h; $try++) {
      $code = ''; for ($i = 0; $i < 5; $i++) $code .= $abc[random_int(0, strlen($abc) - 1)];
      $h = @fopen(roomFile($code), 'x');
    }
    if (!$h) fail('No se pudo crear la sala, intenta otra vez', 500);
    $S = room($code); $tok = token();
    $S['players'][] = ['name' => cleanName($in['name'] ?? ''), 'tok' => $tok, 'hand' => [], 'deal' => [], 'ult' => 0, 'wins' => 0];
    ev($S, ['k' => 'join', 'p' => 0]);
    flock($h, LOCK_EX); fwrite($h, json_encode($S, JSON_UNESCAPED_UNICODE)); fflush($h); flock($h, LOCK_UN); fclose($h);
    out(['tok' => $tok, 'view' => view($S, 0)]);
  }

  case 'join': {
    $code = validCode($in['code'] ?? ''); $name = cleanName($in['name'] ?? ''); $tok = (string)($in['tok'] ?? '');
    $res = ['tok' => '', 'me' => -1];
    $S = locked($code, function (&$S) use ($name, $tok, &$res) {
      if ($tok !== '') foreach ($S['players'] as $i => $P) if (hash_equals($P['tok'], $tok)) { $res = ['tok' => $tok, 'me' => $i]; return false; }
      if ($S['status'] === 'play') err('El duelo ya empezó. Espera la revancha y vuelve a entrar.');
      if (count($S['players']) >= 4) err('La sala está llena (máximo 4 jugadores)');
      $t = token();
      $S['players'][] = ['name' => $name, 'tok' => $t, 'hand' => [], 'deal' => [], 'ult' => 0, 'wins' => 0];
      $me = count($S['players']) - 1; ev($S, ['k' => 'join', 'p' => $me]);
      $res = ['tok' => $t, 'me' => $me]; return true;
    });
    out(['tok' => $res['tok'], 'view' => view($S, $res['me'])]);
  }

  case 'state': {
    $code = validCode($in['code'] ?? ''); $S = readRoom($code);
    try { $me = who($S, $in['tok'] ?? ''); } catch (GameError $e) { fail($e->getMessage(), 403); }
    if ((int)($in['since'] ?? -1) >= $S['seq']) out(['same' => 1, 'idle' => max(0, time() - ($S['tt'] ?? time()))]);
    out(['view' => view($S, $me)]);
  }

  case 'start': case 'again': case 'play': case 'draw': case 'pass': case 'nudge': case 'leave': {
    $code = validCode($in['code'] ?? ''); $me = -1; $gone = false;
    $S = locked($code, function (&$S) use ($a, $in, &$me, &$gone) {
      $me = who($S, $in['tok'] ?? '');
      switch ($a) {
        case 'start': case 'again':
          if ($me !== $S['host']) err('Solo el que creó la sala puede empezar');
          if ($S['status'] === 'play') err('Ya están jugando');
          startGame($S); break;
        case 'play': play($S, $me, (int)($in['id'] ?? -1), $in['col'] ?? -1, !empty($in['ult'])); break;
        case 'draw': draw($S, $me); break;
        case 'pass': pass($S, $me); break;
        case 'nudge':
          if ($S['status'] !== 'play') err('La partida no está en juego');
          if ($S['turn'] === $me) err('Es tu turno');
          if (time() - ($S['tt'] ?? 0) < TURN_WAIT) err('Todavía tiene tiempo para jugar');
          $t = $S['turn']; ev($S, ['k' => 'nudge', 'p' => $t]);
          if ($S['pend'] > 0) draw($S, $t);
          elseif ($S['drew'] >= 0) pass($S, $t);
          else { draw($S, $t); if ($S['drew'] >= 0) pass($S, $t); }
          break;
        case 'leave':
          if ($S['status'] === 'play') err('No puedes salir a mitad del duelo');
          array_splice($S['players'], $me, 1);
          if (!count($S['players'])) { $gone = true; return false; }
          if ($S['host'] === $me) $S['host'] = 0; elseif ($S['host'] > $me) $S['host']--;
          $S['lastWinner'] = -1; ev($S, ['k' => 'join', 'p' => -1]); $me = -1; break;
      }
      return true;
    });
    if ($gone) { @unlink(roomFile($code)); out(['ok' => 1]); }
    if ($me < 0) out(['ok' => 1]);
    out(['view' => view($S, $me)]);
  }

  default:
    fail('Acción desconocida');
}
