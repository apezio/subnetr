<?php
declare(strict_types=1);

use App\IpMath6;

// ipToBin / binToIp round-trip
check('ipToBin ::',          IpMath6::ipToBin('::') === str_repeat("\0", 16));
check('ipToBin invalid v4',  IpMath6::ipToBin('10.0.0.1') === null);
check('ipToBin garbage',     IpMath6::ipToBin('not-an-ip') === null);
check('ipToBin empty',       IpMath6::ipToBin('') === null);
check('binToIp round-trip',  IpMath6::binToIp(IpMath6::ipToBin('2001:db8::1') ?? '') === '2001:db8::1');
check('binToIp compresses',  IpMath6::binToIp(IpMath6::ipToBin('2001:0db8:0000:0000:0000:0000:0000:0001') ?? '') === '2001:db8::1');

// netmaskBin / wildcardBin
check('netmask /0 all zero',   IpMath6::netmaskBin(0) === str_repeat("\0", 16));
check('netmask /128 all ones', IpMath6::netmaskBin(128) === str_repeat("\xff", 16));
check('netmask /48',           IpMath6::netmaskBin(48) === str_repeat("\xff", 6) . str_repeat("\0", 10));
check('netmask /64',           IpMath6::netmaskBin(64) === str_repeat("\xff", 8) . str_repeat("\0", 8));
check('netmask /4 partial',    IpMath6::netmaskBin(4) === "\xf0" . str_repeat("\0", 15));
check('wildcard /48',          IpMath6::wildcardBin(48) === str_repeat("\0", 6) . str_repeat("\xff", 10));

// parseCidr happy path
$c = IpMath6::parseCidr('2001:db8::/32');
check('parseCidr 2001:db8::/32',
    $c !== null
    && $c['family'] === 'v6'
    && $c['prefix'] === 32
    && $c['start_bin'] === IpMath6::ipToBin('2001:db8::')
    && $c['end_bin']   === IpMath6::ipToBin('2001:db8:ffff:ffff:ffff:ffff:ffff:ffff')
);

$c = IpMath6::parseCidr('::/0');
check('parseCidr ::/0',
    $c !== null
    && $c['start_bin'] === str_repeat("\0", 16)
    && $c['end_bin']   === str_repeat("\xff", 16)
);

$c = IpMath6::parseCidr('2001:db8::1/128');
check('parseCidr /128 single host',
    $c !== null && $c['start_bin'] === $c['end_bin'] && $c['start_bin'] === IpMath6::ipToBin('2001:db8::1')
);

$c = IpMath6::parseCidr('fe80::/10');
check('parseCidr fe80::/10', $c !== null && $c['prefix'] === 10);

// parseCidr rejection
check('parseCidr unaligned',     IpMath6::parseCidr('2001:db8::1/64') === null);
check('parseCidr bad prefix',    IpMath6::parseCidr('2001:db8::/129') === null);
check('parseCidr v4 rejected',   IpMath6::parseCidr('10.0.0.0/24') === null);
check('parseCidr garbage',       IpMath6::parseCidr('nope') === null);
check('parseCidr missing slash', IpMath6::parseCidr('2001:db8::') === null);
check('parseCidr negative',      IpMath6::parseCidr('2001:db8::/-1') === null);

// endAddrBin / formatCidr
check('endAddrBin /64',
    IpMath6::endAddrBin(IpMath6::ipToBin('2001:db8:0:1::') ?? '', 64)
        === IpMath6::ipToBin('2001:db8:0:1:ffff:ffff:ffff:ffff'));
check('formatCidr',
    IpMath6::formatCidr(IpMath6::ipToBin('2001:db8::') ?? '', 48) === '2001:db8::/48');

// contains / overlaps
$s = IpMath6::ipToBin('2001:db8::') ?? '';
$e = IpMath6::ipToBin('2001:db8:ffff:ffff:ffff:ffff:ffff:ffff') ?? '';
check('contains inside',  IpMath6::contains($s, $e, IpMath6::ipToBin('2001:db8:0:1::5') ?? '') === true);
check('contains low',     IpMath6::contains($s, $e, $s) === true);
check('contains high',    IpMath6::contains($s, $e, $e) === true);
check('contains outside', IpMath6::contains($s, $e, IpMath6::ipToBin('2001:db9::') ?? '') === false);
check('overlaps disjoint',
    IpMath6::overlaps(
        IpMath6::ipToBin('2001:db8::') ?? '',   IpMath6::ipToBin('2001:db8::ffff') ?? '',
        IpMath6::ipToBin('2001:db8:1::') ?? '', IpMath6::ipToBin('2001:db8:1::ffff') ?? ''
    ) === false);
check('overlaps nested',
    IpMath6::overlaps($s, $e,
        IpMath6::ipToBin('2001:db8:0:5::') ?? '', IpMath6::ipToBin('2001:db8:0:5::ff') ?? '') === true);

// siblingBin
$lo = IpMath6::ipToBin('2001:db8::') ?? '';
$hi = IpMath6::ipToBin('2001:db8:8000::') ?? '';   // the /33 sibling of 2001:db8::/33
$sib = IpMath6::siblingBin($lo, 33);
check('sibling of lower /33 is upper', $sib !== null && $sib['start_bin'] === $hi);
$sib = IpMath6::siblingBin($hi, 33);
check('sibling of upper /33 is lower', $sib !== null && $sib['start_bin'] === $lo);
$sib = IpMath6::siblingBin($lo, 33);
check('sibling parent is /32',
    $sib !== null
    && $sib['parent_start_bin'] === IpMath6::ipToBin('2001:db8::')
    && $sib['parent_end_bin']   === IpMath6::ipToBin('2001:db8:ffff:ffff:ffff:ffff:ffff:ffff'));
check('sibling of /0 is null', IpMath6::siblingBin(str_repeat("\0", 16), 0) === null);

// blockSizeBin / addBin — stepping to the next aligned child
$step = IpMath6::blockSizeBin(64);                 // 2^(128-64) = next /64
check('addBin steps one /64',
    IpMath6::addBin(IpMath6::ipToBin('2001:db8:0:0::') ?? '', $step)
        === IpMath6::ipToBin('2001:db8:0:1::'));
check('addBin carries across bytes',
    IpMath6::addBin(IpMath6::ipToBin('2001:db8:0:ffff::') ?? '', $step)
        === IpMath6::ipToBin('2001:db8:1::'));

// addressCountLabel
check('count /128', IpMath6::addressCountLabel(128) === '1');
check('count /64',  IpMath6::addressCountLabel(64) === '2^64');
check('count /0',   IpMath6::addressCountLabel(0) === '2^128');
