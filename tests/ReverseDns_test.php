<?php
declare(strict_types=1);

use App\IpMath;
use App\ReverseDns;

// ptrName
check('ptrName 10.0.0.42',     ReverseDns::ptrName(IpMath::ipToInt('10.0.0.42') ?? -1) === '42.0.0.10.in-addr.arpa.');
check('ptrName 192.168.5.1',   ReverseDns::ptrName(IpMath::ipToInt('192.168.5.1') ?? -1) === '1.5.168.192.in-addr.arpa.');
check('ptrName 0.0.0.0',       ReverseDns::ptrName(0) === '0.0.0.0.in-addr.arpa.');
check('ptrName 255.255.255.255', ReverseDns::ptrName(IpMath::V4_MAX) === '255.255.255.255.in-addr.arpa.');

// ptrNameToInt — round-trip and rejections
check('ptrNameToInt round-trip', ReverseDns::ptrNameToInt('42.0.0.10.in-addr.arpa.') === IpMath::ipToInt('10.0.0.42'));
check('ptrNameToInt no trailing dot', ReverseDns::ptrNameToInt('1.5.168.192.in-addr.arpa') === IpMath::ipToInt('192.168.5.1'));
check('ptrNameToInt uppercase',  ReverseDns::ptrNameToInt('1.5.168.192.IN-ADDR.ARPA.') === IpMath::ipToInt('192.168.5.1'));
check('ptrNameToInt zone apex (3 labels)', ReverseDns::ptrNameToInt('5.168.192.in-addr.arpa.') === null);
check('ptrNameToInt octet > 255', ReverseDns::ptrNameToInt('999.0.0.10.in-addr.arpa.') === null);
check('ptrNameToInt non-numeric', ReverseDns::ptrNameToInt('x.0.0.10.in-addr.arpa.') === null);
check('ptrNameToInt ip6.arpa',   ReverseDns::ptrNameToInt('1.0.0.0.ip6.arpa.') === null);
check('ptrNameToInt garbage',    ReverseDns::ptrNameToInt('example.com.') === null);
check('ptrNameToInt empty',      ReverseDns::ptrNameToInt('') === null);

// zoneNameToRange — /24, /16, /8
$r24 = ReverseDns::zoneNameToRange('5.168.192.in-addr.arpa.');
check('zoneRange /24', $r24 !== null
    && $r24[0] === IpMath::ipToInt('192.168.5.0')
    && $r24[1] === IpMath::ipToInt('192.168.5.255'));

$r16 = ReverseDns::zoneNameToRange('168.192.in-addr.arpa.');
check('zoneRange /16', $r16 !== null
    && $r16[0] === IpMath::ipToInt('192.168.0.0')
    && $r16[1] === IpMath::ipToInt('192.168.255.255'));

$r8 = ReverseDns::zoneNameToRange('10.in-addr.arpa.');
check('zoneRange /8', $r8 !== null
    && $r8[0] === IpMath::ipToInt('10.0.0.0')
    && $r8[1] === IpMath::ipToInt('10.255.255.255'));

// zoneNameToRange — rejections
check('zoneRange 4 labels (host)', ReverseDns::zoneNameToRange('1.5.168.192.in-addr.arpa.') === null);
check('zoneRange apex',            ReverseDns::zoneNameToRange('in-addr.arpa.') === null);
check('zoneRange classless RFC2317', ReverseDns::zoneNameToRange('0/25.5.168.192.in-addr.arpa.') === null);
check('zoneRange not reverse',     ReverseDns::zoneNameToRange('example.com.') === null);

// Integration sanity: a PTR inside a /24 zone decodes to an IP within that zone's range.
$zr = ReverseDns::zoneNameToRange('5.168.192.in-addr.arpa.');
$ip = ReverseDns::ptrNameToInt('200.5.168.192.in-addr.arpa.');
check('ptr within zone range', $zr !== null && $ip !== null && $ip >= $zr[0] && $ip <= $zr[1]);
