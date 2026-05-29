<?php
declare(strict_types=1);

use App\IpMath;

// ipToInt / intToIp round-trip
check('ipToInt 0.0.0.0',        IpMath::ipToInt('0.0.0.0') === 0);
check('ipToInt 255.255.255.255', IpMath::ipToInt('255.255.255.255') === IpMath::V4_MAX);
check('ipToInt 10.0.0.42',      IpMath::ipToInt('10.0.0.42') === 167772202);
check('ipToInt invalid',         IpMath::ipToInt('999.0.0.0') === null);
check('ipToInt empty',           IpMath::ipToInt('') === null);
check('intToIp round-trip',      IpMath::intToIp(IpMath::ipToInt('192.168.1.1') ?? -1) === '192.168.1.1');

// netmask / wildcard
check('netmask /0',  IpMath::netmask(0) === 0);
check('netmask /24', IpMath::netmask(24) === 0xFFFFFF00);
check('netmask /32', IpMath::netmask(32) === (int) IpMath::V4_MAX);
check('wildcard /24', IpMath::wildcard(24) === 0x000000FF);
check('wildcard /0',  IpMath::wildcard(0) === (int) IpMath::V4_MAX);

// blockSize
check('blockSize /24', IpMath::blockSize(24) === 256);
check('blockSize /32', IpMath::blockSize(32) === 1);
check('blockSize /0',  IpMath::blockSize(0) === (int)(IpMath::V4_MAX + 1));

// parseCidr happy path
$c = IpMath::parseCidr('10.0.0.0/24');
check('parseCidr 10.0.0.0/24',
    $c !== null
    && $c['start'] === IpMath::ipToInt('10.0.0.0')
    && $c['end']   === IpMath::ipToInt('10.0.0.255')
    && $c['prefix'] === 24
);

$c = IpMath::parseCidr('192.168.0.0/16');
check('parseCidr 192.168.0.0/16',
    $c !== null
    && $c['start'] === IpMath::ipToInt('192.168.0.0')
    && $c['end']   === IpMath::ipToInt('192.168.255.255')
);

$c = IpMath::parseCidr('192.168.1.5/32');
check('parseCidr /32 single host',
    $c !== null && $c['start'] === $c['end'] && $c['start'] === IpMath::ipToInt('192.168.1.5')
);

// parseCidr rejection
check('parseCidr unaligned 10.0.0.5/24', IpMath::parseCidr('10.0.0.5/24') === null);
check('parseCidr unaligned 10.10.10.0/8', IpMath::parseCidr('10.10.10.0/8') === null);
check('parseCidr bad prefix',           IpMath::parseCidr('10.0.0.0/33') === null);
check('parseCidr garbage',              IpMath::parseCidr('not-an-ip')   === null);
check('parseCidr missing slash',        IpMath::parseCidr('10.0.0.0')    === null);
check('parseCidr negative prefix',      IpMath::parseCidr('10.0.0.0/-1') === null);

// endAddr / formatCidr
check('endAddr 10.0.0.0/24',
    IpMath::endAddr(IpMath::ipToInt('10.0.0.0'), 24) === IpMath::ipToInt('10.0.0.255'));
check('formatCidr',
    IpMath::formatCidr(IpMath::ipToInt('10.1.2.0'), 24) === '10.1.2.0/24');

// containsIp
check('containsIp inside',
    IpMath::containsIp(
        IpMath::ipToInt('10.0.0.0'),
        IpMath::ipToInt('10.0.0.255'),
        IpMath::ipToInt('10.0.0.128')
    ) === true
);
check('containsIp boundary low',
    IpMath::containsIp(
        IpMath::ipToInt('10.0.0.0'),
        IpMath::ipToInt('10.0.0.255'),
        IpMath::ipToInt('10.0.0.0')
    ) === true
);
check('containsIp outside',
    IpMath::containsIp(
        IpMath::ipToInt('10.0.0.0'),
        IpMath::ipToInt('10.0.0.255'),
        IpMath::ipToInt('10.0.1.0')
    ) === false
);

// overlaps
check('overlaps disjoint',
    IpMath::overlaps(
        IpMath::ipToInt('10.0.0.0'), IpMath::ipToInt('10.0.0.255'),
        IpMath::ipToInt('10.0.1.0'), IpMath::ipToInt('10.0.1.255')
    ) === false
);
check('overlaps touching',
    // adjacent but not overlapping: 10.0.0.255 vs 10.0.1.0
    IpMath::overlaps(
        IpMath::ipToInt('10.0.0.0'), IpMath::ipToInt('10.0.0.255'),
        IpMath::ipToInt('10.0.1.0'), IpMath::ipToInt('10.0.1.255')
    ) === false
);
check('overlaps nested',
    IpMath::overlaps(
        IpMath::ipToInt('10.0.0.0'),   IpMath::ipToInt('10.0.255.255'),
        IpMath::ipToInt('10.0.128.0'), IpMath::ipToInt('10.0.128.255')
    ) === true
);
check('overlaps partial',
    IpMath::overlaps(
        IpMath::ipToInt('10.0.0.0'),   IpMath::ipToInt('10.0.0.127'),
        IpMath::ipToInt('10.0.0.64'),  IpMath::ipToInt('10.0.0.191')
    ) === true
);

// sibling
$lower = IpMath::ipToInt('10.0.0.0');
$upper = IpMath::ipToInt('10.0.0.128');
$sib = IpMath::sibling($lower, 25);
check('sibling of lower /25 is upper',
    $sib !== null && $sib['start'] === $upper);
$sib = IpMath::sibling($upper, 25);
check('sibling of upper /25 is lower',
    $sib !== null && $sib['start'] === $lower);
$sib = IpMath::sibling($lower, 24);
check('sibling of /24 across /23 boundary',
    $sib !== null && $sib['start'] === IpMath::ipToInt('10.0.1.0'));
$sib = IpMath::sibling(0, 0);
check('sibling of /0 is null', $sib === null);

// usableCount
check('usable /24', IpMath::usableCount(24) === 254);
check('usable /30', IpMath::usableCount(30) === 2);
check('usable /31', IpMath::usableCount(31) === 2);
check('usable /32', IpMath::usableCount(32) === 1);
