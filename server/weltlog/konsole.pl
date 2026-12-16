#!/usr/bin/perl
# Silberwacht Welt-Konsole (SW-433): zeichnet docker logs aus dem kanonischen Weltlog logs/welt.jsonl.
#
#   tail -n +1 -F logs/welt.jsonl | perl konsole.pl            Live: Start-Checkliste, danach Laufbetrieb
#   perl konsole.pl --kopf --start logs/start.log </dev/null   Logo + Kopfblock (Zahlen aus der Datenbank) + Vorbereitung
#   perl konsole.pl --vorschau welt.jsonl                       Datei einmal zeichnen (zum Prüfen, ohne Bündel-Takt)
#   perl konsole.pl --text --seit 30m [--logs /sw/server/logs]   Weltlog eines Zeitraums als Textzeilen für Skripte und Tests
#        („Zeit Stufe [logger] [SW Bereich] Text“, ungefiltert; --seit 45m | 24h | 1h30m0s | 2026-12-05T19:00:00Z).
#        Liest welt.jsonl samt Sicherungen welt.jsonl.<Zeit> im Zeitraum, ohne welt.jsonl Server.log – statt „docker logs“.
#
# Stil: SW_KONSOLE_STIL=segmente (Standard, Powerline-Pfeile wie Powerlevel10k – braucht eine Nerd/Powerline-Schrift)
#       oder schlicht (läuft in jedem Terminal). Farben: 24-Bit (Truecolor). SW_KONSOLE_FARBE=0 schaltet Farben ab.
# Tabellen (ohne Neubau änderbar): konfig/weltlog/{bereiche,bekannt,uebersetzung}.json – dieselbe Bereichs- und
# Farbtabelle liest die Verwaltungs-Konsole. Nichts geht verloren: welt.jsonl behält jede Zeile, hier wird nur gezeichnet.
use strict;
use warnings;
use utf8;
use IO::Select;
use POSIX qw(strftime mktime);
use Getopt::Long;

# Nur perl-base im Weltimage: kein JSON::PP, kein Encode, kein Time::Local – darum ein kleiner eigener JSON-Leser.
binmode STDOUT, ':utf8';
$| = 1;

my %opt = (daten => $ENV{SW_WELTLOG_DATEN} || '/sw/repo/konfig/weltlog',
           stil  => $ENV{SW_KONSOLE_STIL} || 'segmente');
GetOptions(\%opt, 'daten=s', 'stil=s', 'kopf', 'start=s', 'vorschau=s', 'konfig=s', 'farbe!', 'text', 'seit=s', 'logs=s') or die "Optionen?\n";
my $FARBE = exists $opt{farbe} ? $opt{farbe} : (($ENV{SW_KONSOLE_FARBE} // '1') ne '0');
my $SEGMENTE = $opt{stil} ne 'schlicht';

sub json_wert {   # erwartet $_ mit pos() am Wertanfang
    /\G\s*/gc;
    if (/\G\{/gc) {
        my %h;
        /\G\s*/gc;
        return \%h if /\G\}/gc;
        while (1) {
            /\G\s*/gc;
            my $k = json_wert();
            /\G\s*:/gc or die "':' erwartet bei " . pos() . "\n";
            $h{$k} = json_wert();
            /\G\s*/gc;
            next if /\G,/gc;
            return \%h if /\G\}/gc;
            die "'}' erwartet bei " . pos() . "\n";
        }
    }
    if (/\G\[/gc) {
        my @a;
        /\G\s*/gc;
        return \@a if /\G\]/gc;
        while (1) {
            push @a, json_wert();
            /\G\s*/gc;
            next if /\G,/gc;
            return \@a if /\G\]/gc;
            die "']' erwartet bei " . pos() . "\n";
        }
    }
    if (/\G"((?:[^"\\]|\\.)*)"/gc) {
        my $t = $1;
        $t =~ s{\\u([dD][89abAB][0-9a-fA-F]{2})\\u([dD][c-fC-F][0-9a-fA-F]{2})}{chr(0x10000 + ((hex($1) - 0xD800) << 10) + hex($2) - 0xDC00)}ge;
        my %esc = (n => "\n", t => "\t", r => "\r", b => "\b", f => "\f");
        $t =~ s{\\(?:u([0-9a-fA-F]{4})|(.))}{defined $1 ? chr(hex $1) : ($esc{$2} // $2)}ges;
        return $t;
    }
    return $1 + 0 if /\G(-?\d+(?:\.\d+)?(?:[eE][-+]?\d+)?)/gc;
    return 1 if /\Gtrue/gc;
    return 0 if /\Gfalse/gc;
    return undef if /\Gnull/gc;
    die "Wert erwartet bei " . (pos() // 0) . "\n";
}
sub json_lesen {   # Zeichenkette (bereits dekodiert) → Perl-Struktur, Fehler = undef
    local $_ = shift;
    pos() = 0;
    my $w = eval { json_wert() };
    return $w;
}
sub lies_json {
    my ($datei) = @_;
    open my $fh, '<', $datei or do { warn "konsole.pl: $datei: $!\n"; return {} };
    local $/; my $roh = <$fh>; close $fh;
    utf8::decode($roh);
    local $_ = $roh;
    pos() = 0;
    my $j = eval { json_wert() };
    warn "konsole.pl: $datei: $@" if $@;
    return ref $j eq 'HASH' ? $j : {};
}
my $B = lies_json("$opt{daten}/bereiche.json");
my $K = lies_json("$opt{daten}/bekannt.json");
my $U = lies_json("$opt{daten}/uebersetzung.json");
my @TEXT    = map { [qr/$_->{muster}/, $_->{bereich}] } @{ $B->{text} || [] };
my @ROUTINE = map { [qr/$_->{muster}/, $_->{art}] } @{ $B->{routine} || [] };
my @BEKANNT = map { qr/$_->{muster}/ } @{ $K->{muster} || [] };
my @UEBER   = map { [qr/$_->{muster}/, $_->{text}] } @{ $U->{regeln} || [] };
my $BUENDEL = $B->{buendeln_sekunden} || 300;
my $GRENZE  = $B->{wiederholung_je_minute} || 20;

# ------------------------------------------------------------------------------------------------------------ Farben
sub rgb { my $h = shift; $h =~ s/^#//; return map { hex } ($h =~ /(..)(..)(..)/) }
sub fg { $FARBE ? sprintf("\e[38;2;%d;%d;%dm", rgb($_[0])) : '' }
sub bg { $FARBE ? sprintf("\e[48;2;%d;%d;%dm", rgb($_[0])) : '' }
sub dick { $FARBE ? "\e[1m$_[0]\e[22m" : $_[0] }
my $AUS = $FARBE ? "\e[0m" : '';
# Powerline-Pfeil nur mit Nerd-/Powerline-Schrift (SW_KONSOLE_PFEILE=1) – Docker-Oberflächen zeigen sonst Kästchen
my $PFEIL = ($ENV{SW_KONSOLE_PFEILE} // '0') eq '1' ? "\x{E0B0}" : '';

my %STUFE = (   # Zeichen, Segment-Hintergrund, Zeichen-/Segmentschrift, Textfarbe
    ok      => ['√', '#2ea043', '#ffffff', '#c9d1d9'],
    info    => ['·', '#30363d', '#9198a1', '#c9d1d9'],
    summe   => ['∑', '#30363d', '#9198a1', '#9198a1'],
    warnung => ['!', '#d29922', '#1f1300', '#e3b341'],
    fehler  => ['×', '#da3633', '#ffffff', '#ff7b72'],
    fatal   => ['××', '#ff0000', '#ffffff', '#ffa198'],
    halt    => ['■', '#6e7681', '#ffffff', '#e6edf3'],
);
sub gruppe_von { my $b = shift; return $B->{bereiche}{$b} // ($b =~ /^Modul / ? 'server' : 'server') }
sub farbe_von  { my $g = shift; return ($B->{gruppen}{$g} || {})->{farbe} || '#6e7681' }

sub breite { my $t = shift; my $n = length $t; $n += () = $t =~ /[\x{1F300}-\x{1FAFF}]/g; return $n }
sub feld {   # Bereich auf feste Breite
    my ($t, $w) = @_;
    $t = substr($t, 0, $w - 1) . '…' if length($t) > $w;
    return $t . (' ' x ($w - length $t));
}
sub zahlen_hervor {   # Zahlen im Klartext fett und hell
    my ($t, $farbe) = @_;
    return $t unless $FARBE;
    $t =~ s/(?<![\w#])(\d[\d.,:]*\d|\d)(?![\w])/\e[1m\e[38;2;240;246;252m$1\e[22m${\fg($farbe)}/g;
    return $t;
}

sub zeile {   # eine fertige Konsolenzeile
    my ($zeit, $stufe, $bereich, $text) = @_;
    my ($zeichen, $sbg, $sfg, $tfarbe) = @{ $STUFE{$stufe} || $STUFE{info} };
    my $gfarbe = farbe_von(gruppe_von($bereich));
    my @teil = split /\n/, $text, -1;
    my $erste = shift(@teil) // '';
    my $o;
    if ($SEGMENTE && $FARBE) {
        # Zeit gedämpft · Stufe als farbiger Block · Bereich in seiner Farbe (ohne Fläche, ruhiger) · Text
        $o = fg('#6e7681') . $zeit . $AUS . ' ' . bg($sbg) . fg($sfg) . ' ' . feld($zeichen, 2) . "\e[49m" . ($PFEIL ? fg($sbg) . $PFEIL : '') . $AUS
           . ' ' . fg($gfarbe) . feld($bereich, 13) . $AUS . ' ' . fg($tfarbe) . zahlen_hervor($erste, $tfarbe) . $AUS;
    } else {
        $o = fg('#6e7681') . $zeit . $AUS . ' ' . fg($sbg eq '#30363d' ? '#9198a1' : $sbg) . feld($zeichen, 2) . $AUS
           . fg($gfarbe) . feld($bereich, 14) . $AUS . fg($tfarbe) . zahlen_hervor($erste, $tfarbe) . $AUS;
    }
    my $einzug = ' ' x ($SEGMENTE && $FARBE ? 28 + length($PFEIL) : 26);
    $o .= "\n" . $einzug . fg('#9198a1') . $_ . $AUS for grep { /\S/ } @teil;
    print "$o\n";
}
sub trenner { my ($t, $farbe) = @_; print fg($farbe || '#484f58') . $t . $AUS . "\n" }

# ------------------------------------------------------------------------------------------------------------ Eingang
sub eingang {   # Zeile aus welt.jsonl (oder Text im Übergang) → {zeit, epoch, stufe, logger, bereich, body, roh}
    my ($l) = @_;
    my %e;
    utf8::decode($l);
    if ($l =~ /^\{/) {
        my $j = json_lesen($l);
        return unless ref $j eq 'HASH';
        my $a = $j->{attributes} || {};
        @e{qw(ts sev logger bereich body)} = ($j->{timestamp} // '', $j->{severity_text} // 'INFO', $a->{logger} // '', $a->{bereich}, $j->{body} // '');
        $e{eigen} = defined $a->{bereich};
    } else {
        if ($l =~ /^(\d{4}-\d\d-\d\d) (\d\d:\d\d:\d\d) (TRACE|DEBUG|INFO|WARN|ERROR|FATAL) \[([^\]]+)\] ?(.*)$/s) {
            @e{qw(ts sev logger body)} = ("$1T$2", $3, $4, $5);
        } else {
            @e{qw(ts sev logger body)} = ('', 'INFO', '', $l);
        }
        if (!defined $e{bereich} && $e{body} =~ s/^\[(?:SW|SW) ([^\]]{1,40})\] ?//) { $e{bereich} = $1; $e{eigen} = 1 }
    }
    $e{roh} = $e{body};
    my ($Y, $M, $D, $h, $m, $s) = $e{ts} =~ /^(\d{4})-(\d\d)-(\d\d)T(\d\d):(\d\d):(\d\d)/;
    $e{zeit}  = defined $h ? "$h:$m:$s" : strftime('%H:%M:%S', localtime);
    $e{epoch} = defined $h ? mktime($s, $m, $h, $D, $M - 1, $Y - 1900, 0, 0, -1) : time;
    if (!defined $e{bereich}) {
        for my $r (@TEXT) {
            if ($e{body} =~ $r->[0]) {
                my ($ende, @g) = ($+[0], $1, $2, $3);
                my $b = $r->[1];
                $b =~ s/\$(\d)/$g[$1 - 1] \/\/ ''/ge;
                $e{bereich} = $b;
                $e{body} = substr($e{body}, $ende);
                $e{eigen} = 1 if $b ne $r->[1];   # [SW X] / „SW X:“ im Text
                last;
            }
        }
    }
    if (!defined $e{bereich}) {
        my $lg = $e{logger};
        $e{bereich} = $B->{logger}{$lg};
        while (!defined $e{bereich} && $lg =~ s/\.[^.]*$//) { $e{bereich} = $B->{logger}{$lg} }
        $e{bereich} //= 'Welt';
    }
    $e{stufe} = $e{sev} eq 'FATAL' ? 'fatal' : $e{sev} eq 'ERROR' ? 'fehler' : $e{sev} eq 'WARN' ? 'warnung'
              : $e{sev} =~ /DEBUG|TRACE/ ? 'debug' : 'info';
    return \%e;
}
sub deutsch {
    my ($t) = @_;
    for my $r (@UEBER) {
        if ($t =~ $r->[0]) {
            my @g = ($1, $2, $3, $4, $5, $6, $7, $8, $9);
            my $n = $r->[1];
            $n =~ s/\$(\d)/$g[$1 - 1] \/\/ ''/ge;
            return $n;
        }
    }
    return $t;
}
sub bekannt { my $t = shift; for (@BEKANNT) { return 1 if $t =~ $_ } return 0 }
sub routine { my $t = shift; for (@ROUTINE) { return $_->[1] if $t =~ $_->[0] } return }
sub schluessel { my $e = shift; (my $k = "$e->{bereich}|$e->{body}") =~ s/\d+/#/g; return $k }
sub tausend { my $n = shift // 0; 1 while $n =~ s/^(\d+)(\d{3})/$1.$2/; return $n }
sub laufzeit { my $s = int(shift // 0); return $s < 3600 ? dauer($s) : sprintf('%d:%02d h', int($s / 3600), int($s % 3600 / 60)) }
sub dauer { my $s = int(shift // 0); return $s < 60 ? "$s s" : sprintf('%d:%02d min', int($s / 60), $s % 60) }

# ------------------------------------------------------------------------------------------------------------ Kopfblock
my @LOGO = (
    '███████╗██╗██╗     ██████╗ ███████╗██████╗ ██╗    ██╗ █████╗  ██████╗██╗  ██╗████████╗',
    '██╔════╝██║██║     ██╔══██╗██╔════╝██╔══██╗██║    ██║██╔══██╗██╔════╝██║  ██║╚══██╔══╝',
    '███████╗██║██║     ██████╔╝█████╗  ██████╔╝██║ █╗ ██║███████║██║     ███████║   ██║   ',
    '╚════██║██║██║     ██╔══██╗██╔══╝  ██╔══██╗██║███╗██║██╔══██║██║     ██╔══██║   ██║   ',
    '███████║██║███████╗██████╔╝███████╗██║  ██║╚███╔███╔╝██║  ██║╚██████╗██║  ██║   ██║   ',
    '╚══════╝╚═╝╚══════╝╚═════╝ ╚══════╝╚═╝  ╚═╝ ╚══╝╚══╝ ╚═╝  ╚═╝ ╚═════╝╚═╝  ╚═╝   ╚═╝   ',
);
my @SILBER = ('#f2f4f7', '#dfe3e8', '#c8ced6', '#b0b8c2', '#98a2ae', '#7d8794');

sub sql1 {   # eine Zeile aus der Datenbank, Fehler = leer
    my ($q) = @_;
    my $cnf = $ENV{SW_MYSQL_CNF} || '/tmp/client.cnf';
    return () unless -r $cnf;
    # Fehlt eine Tabelle (erster Weltstart, Modul legt sie erst an), soll nichts im Log stehen: „Fehler = leer“
    open my $alt, '>&', \*STDERR; open STDERR, '>', '/dev/null';
    my $ok = open my $fh, '-|', 'mysql', "--defaults-extra-file=$cnf", '-N', '-B', '-e', $q;
    open STDERR, '>&', $alt; close $alt;
    return () unless $ok;
    binmode $fh, ':utf8';
    my $l = <$fh>; close $fh;
    return () unless defined $l;
    chomp $l;
    return map { $_ eq 'NULL' ? undef : $_ } split /\t/, $l, -1;
}
sub konf_wert {
    my ($datei, $schl) = @_;
    open my $fh, '<', $datei or return;
    while (<$fh>) { return $1 if /^\s*\Q$schl\E\s*=\s*"?([^"\r\n]*?)"?\s*$/ }
    return;
}
sub kapitel_titel {
    my ($phase) = @_;
    open my $fh, '<:utf8', '/sw/repo/lua_scripts/Wissensdatenbank/Kapitel.lua' or return;
    while (<$fh>) { return $1 if /phase\s*=\s*"\Q$phase\E".*?titel\s*=\s*"([^"]+)"/ }
    return;
}
sub kopf_zeile { my ($marke, $farbe, $text) = @_; print fg($farbe) . feld($marke, 13) . $AUS . fg('#c9d1d9') . zahlen_hervor($text, '#c9d1d9') . $AUS . "\n" }

sub kopfblock {
    my $strich = '  ' . ('─' x 86);
    # Logo nur beim ersten Start des Containers: docker logs behält bei Neustarts den alten Inhalt (/tmp lebt genauso lang)
    my $merker = '/tmp/sw-konsole-logo';
    if (-e $merker) {
        print "\n" . fg('#c8ced6') . '  ━━━━ Silberwacht · Neustart ' . strftime('%d.%m. %H:%M', localtime) . ' ' . ('━' x 58) . $AUS . "\n";
    } else {
        open my $m, '>', $merker; close $m if $m;
        print "\n";
        print fg($SILBER[$_]) . "  $LOGO[$_]" . $AUS . "\n" for 0 .. $#LOGO;
        trenner($strich);
        print '  ' . fg('#e6edf3') . 'Deutscher WoW-Server (3.3.5a) mit lebendiger Welt – Bots leben, handeln, reisen und erzählen mit dir.' . $AUS . "\n";
        print '  ' . fg('#9198a1') . 'Zeitalter für Zeitalter von Classic bis Nordend, Kapitel für Kapitel erzählt.' . $AUS . "\n";
        trenner($strich);
    }

    my $konf  = $opt{konfig} || '/sw/server/configs/worldserver.conf';
    my $phase = $ENV{SW_PHASE} // '';
    my $stufe = konf_wert($konf, 'MaxPlayerLevel') // '';
    my %ZA = (1 => 'Classic', 2 => 'Scherbenwelt', 3 => 'Nordend');
    my $za = $phase =~ /^(\d)_/ ? ($ZA{$1} // '') . " (Phase $phase)" : $phase;
    my $titel = $phase ? kapitel_titel($phase) : undef;
    kopf_zeile('  Zeitalter', farbe_von('ereignis'),  join ' · ', grep { length } ($za, $titel ? "Kapitel „$titel“" : '', $stufe ? "Höchststufe $stufe" : ''));

    my ($konten) = sql1(q{SELECT COUNT(*) FROM acore_auth.account WHERE username NOT LIKE 'RNDBOT%' AND username NOT LIKE 'AHBOT%'});
    my ($bots, $chars, $gold) = sql1(q{SELECT SUM(a.username LIKE 'RNDBOT%'), SUM(a.username NOT LIKE 'RNDBOT%' AND a.username NOT LIKE 'AHBOT%'), ROUND(SUM(c.money)/10000) FROM acore_characters.characters c JOIN acore_auth.account a ON a.id = c.account});
    my ($gilden) = sql1('SELECT COUNT(*) FROM acore_characters.guild');
    my ($zname, $zzeit) = sql1(q{SELECT c.name, c.logout_time FROM acore_characters.characters c JOIN acore_auth.account a ON a.id = c.account WHERE a.username NOT LIKE 'RNDBOT%' AND a.username NOT LIKE 'AHBOT%' AND c.logout_time > 0 ORDER BY c.logout_time DESC LIMIT 1});
    my @bew;
    push @bew, tausend($konten) . ' Spielerkonten' if defined $konten;
    push @bew, tausend($chars) . ' Charaktere' if defined $chars;
    push @bew, tausend($bots) . ' Bots' if defined $bots;
    push @bew, tausend($gilden) . ' Gilden' if defined $gilden;
    push @bew, "zuletzt online: $zname (" . strftime('%d.%m. %H:%M', localtime $zzeit) . ')' if $zname;
    kopf_zeile('  Bewohner', farbe_von('spieler'), join(' · ', @bew)) if @bew;

    my ($auk) = sql1('SELECT COUNT(*) FROM acore_characters.auctionhouse');
    my ($glut) = sql1('SELECT ROUND(AVG(glut)) FROM acore_characters.sw_lg_zustand');
    my ($kopfgeld) = sql1('SELECT COUNT(*) FROM acore_characters.sw_lg_kopfgeld WHERE kopfgeld > 0');
    my @wl;
    push @wl, tausend($gold) . ' Gold im Umlauf' if defined $gold;
    push @wl, tausend($auk) . ' Auktionen' if defined $auk;
    push @wl, "Lebensglut Ø $glut" if defined $glut;
    push @wl, tausend($kopfgeld) . ' Kopfgelder ausgesetzt' if defined $kopfgeld;
    kopf_zeile('  Leben', farbe_von('lebensglut'), join(' · ', @wl)) if @wl;

    my ($version) = sql1(q{SELECT option_value FROM acore_cms.wp_options WHERE option_name = 'sw_version'});
    my ($starts, $lief) = sql1('SELECT COUNT(*), (SELECT uptime FROM acore_auth.uptime ORDER BY starttime DESC LIMIT 1, 1) FROM acore_auth.uptime');
    my @st;
    push @st, "Version $version" if $version;
    push @st, $ENV{SW_REALM_NAME} if $ENV{SW_REALM_NAME};
    push @st, tausend(($starts // 0) + 1) . '. Start' if defined $starts;
    push @st, 'letzter Lauf ' . dauer($lief) if $lief;
    kopf_zeile('  Stand', farbe_von('server'), join(' · ', @st)) if @st;
    trenner($strich);
}

sub vorbereitung {   # Zeilen des Entrypoints (logs/start.log) auf zwei Zeilen verdichtet, Unbekanntes einzeln
    my ($datei) = @_;
    open my $fh, '<:utf8', $datei or return;
    my (%ruhen, @over, %ki, $modell, $prog, @rest, @warn, @fehl, $still);
    my $zeit = strftime('%H:%M:%S', localtime);
    while (my $l = <$fh>) {
        chomp $l;
        $l =~ s/\e\[[0-9;]*m//g;
        $l =~ s/^\s*(?:==>|->)\s*//;
        $zeit = $1 if $l =~ s/^\S+ (\d\d:\d\d:\d\d) //;
        next unless $l =~ /\S/;
        if    ($l =~ /^(?:WARNUNG|WARN|Warnung)\b:?\s*(.*)/) { push @warn, $1 }
        elsif ($l =~ /^(?:FEHLER|ERROR|Fehler)\b:?\s*(.*)/) { push @fehl, $1 }
        elsif ($l =~ /^Phase \S+: (NPCs|Quests|Transporter) späterer Zeitalter (?:ruhen|gesperrt) \((\d+)\)/) { $ruhen{$1} = $2 }
        elsif ($l =~ /^Override: (\S+)/) { push @over, $1 }
        elsif ($l =~ /^Progression: Phase (\S+) → Level (\d+)/) { $prog = "Phase $1 · Stufe $2" }
        elsif ($l =~ /^(mod-pbc|Director): (\S+) (\S+)/) { $ki{ $1 eq 'mod-pbc' ? 'Begleiter' : 'Director' } = 1; ($modell = "$2 $3") =~ s{ \S*/}{ } }
        elsif ($l =~ /^Voice-Chat: /) { $ki{Sprachchat} = 1 }
        elsif ($l =~ /^(?:Phase \S+(?: \(\w+\))?: (?:Belagerung|Stufenverteilung)|Weltwissen:|Ruhestand:|Laufzeit-Konfiguration)/) { $still++ }
        else { push @rest, $l }
    }
    my @z;
    push @z, $prog if $prog;
    push @z, join(', ', map { tausend($ruhen{$_}) . " $_" } grep { $ruhen{$_} } qw(NPCs Quests Transporter)) . ' späterer Zeitalter ruhen' if %ruhen;
    push @z, scalar(@over) . ' Overrides' if @over;
    push @z, "$still Details in start.log" if $still;
    zeile($zeit, 'ok', 'Vorbereitung', join(' · ', @z)) if @z;
    zeile($zeit, 'ok', 'KI', join(', ', grep { $ki{$_} } qw(Begleiter Director Sprachchat)) . ' bereit' . ($modell ? " · $modell" : '')) if %ki;
    zeile($zeit, 'info', 'Vorbereitung', $_) for @rest;
    zeile($zeit, 'warnung', 'Vorbereitung', $_) for @warn;
    zeile($zeit, 'fehler', 'Vorbereitung', $_) for @fehl;
}

sub seit_epoch {   # 45m, 24h, 1h30m0s, 90s, ISO-Zeit (Z = UTC) → Epoche
    my ($w) = @_;
    return 0 unless defined $w && length $w;
    if ($w =~ /^(\d{4})-(\d\d)-(\d\d)[T ](\d\d):(\d\d):(\d\d)(Z?)/) {
        my $e = mktime($6, $5, $4, $3, $2 - 1, $1 - 1900, 0, 0, -1);
        $e += mktime(localtime $e) - mktime(gmtime $e) if $7;
        return $e;
    }
    my ($sek, $rest) = (0, $w);
    while ($rest =~ s/^(\d+(?:\.\d+)?)(ms|h|m|s)//) { $sek += $1 * { ms => 0.001, h => 3600, m => 60, s => 1 }->{$2} }
    die "--seit: unbekannte Angabe „$w“\n" if length $rest;
    return time - $sek;
}
if ($opt{text}) {
    my $dir = $opt{logs} || '/sw/server/logs';
    my $ab = seit_epoch($opt{seit});
    opendir my $dh, $dir or die "$dir: $!\n";
    my @dateien = sort { (stat $a)[9] <=> (stat $b)[9] }
                  grep { -f $_ && (stat $_)[9] >= $ab } map { "$dir/$_" } grep { /^welt\.jsonl(?:\.\d[\w. -]*)?$/ && !/\.gz$/ } readdir $dh;
    @dateien = ("$dir/Server.log") if !@dateien && -f "$dir/Server.log";
    my $drin = 0;
    for my $f (@dateien) {
        open my $fh, '<', $f or next;
        while (my $l = <$fh>) {
            chomp $l;
            utf8::decode($l);
            if ($l =~ /^\{/) {
                my $j = json_lesen($l);
                next unless ref $j eq 'HASH';
                my $a = $j->{attributes} || {};
                my ($Y, $M, $D, $h, $m, $s) = ($j->{timestamp} // '') =~ /^(\d{4})-(\d\d)-(\d\d)T(\d\d):(\d\d):(\d\d)/ or next;
                $drin = mktime($s, $m, $h, $D, $M - 1, $Y - 1900, 0, 0, -1) >= $ab;
                next unless $drin;
                print "$Y-$M-$D $h:$m:$s " . ($j->{severity_text} // 'INFO') . ' [' . ($a->{logger} // '?') . '] '
                    . (defined $a->{bereich} ? "[SW $a->{bereich}] " : '') . ($j->{body} // '') . "\n";
            } else {
                $drin = mktime($6, $5, $4, $3, $2 - 1, $1 - 1900, 0, 0, -1) >= $ab if $l =~ /^(\d{4})-(\d\d)-(\d\d) (\d\d):(\d\d):(\d\d) /;
                print "$l\n" if $drin;
            }
        }
    }
    exit 0;
}

if ($opt{kopf}) {
    kopfblock();
    vorbereitung($opt{start}) if $opt{start};
    exit 0;
}

# ------------------------------------------------------------------------------------------------------------ Ablauf
my $phase = 'start';                       # start → bereit
my (%db, $db_fertig, $t0, $t_db, $t_skripte, %welt, $bot_konten, $bot_stufen, $rev);
my ($bekannt_n, %neu, @neu_reihe) = (0);
my (%buendel, %bremse, %sys, @sys_reihe);
my ($buendel_seit, $bremse_runde, $t_bereit) = (time, 0, 0);
my $NACHLAUF = 120;   # so lange nach „ready…“ melden Module noch Ladezeilen – wie Start behandeln
my %DBNAME = (Auth => 'Konten', Character => 'Charaktere', World => 'Welt', Playerbots => 'Bots');
my @WELTZAHL = ([qr/^>> Loaded (\d+) creature templates? /i, 'NPC-Vorlagen'], [qr/^>> Loaded (\d+) creatures? /i, 'NPCs'],
                [qr/^>> Loaded (\d+) gameobjects? /i, 'Objekte'], [qr/^>> Loaded (\d+) [Qq]uests? (?:definitions )?in /, 'Quests']);

sub start_ende {   # bei „ready…“: Bots abschließen + Lagebild
    my ($e) = @_;
    my @b;
    push @b, tausend($bot_konten) . ' Bot-Konten' if $bot_konten;
    push @b, "Reiseziele für $bot_stufen Stufen" if $bot_stufen;
    zeile($e->{zeit}, 'ok', 'Bots', join(' · ', @b) . ' (' . dauer($e->{epoch} - ($t_skripte // $e->{epoch})) . ')') if @b;
    my $n = scalar keys %neu;
    my @l = ('Welt bereit nach ' . dauer($e->{epoch} - ($t0 // $e->{epoch})));
    push @l, "Kern $rev" if $rev;
    push @l, tausend($bekannt_n) . ' bekannte Hinweise';
    push @l, $n ? "$n neue" : 'keine neuen';
    start_mehr_raus($e->{zeit});
    zeile($e->{zeit}, $n ? 'warnung' : 'ok', 'Lagebild', join(' · ', @l));
    for my $k (@neu_reihe) {
        my $x = $neu{$k};
        zeile($x->{zeit}, $x->{stufe}, $x->{bereich}, ($x->{n} > 1 ? "$x->{n}× " : '') . kurz(deutsch($x->{body})));
        $x->{gezeigt} = 1;
    }
    $phase = 'nachlauf';
    $t_bereit = $buendel_seit = $e->{epoch};
}

sub im_start {
    my ($e) = @_;
    $t0 //= $e->{epoch};
    my ($lg, $body) = ($e->{logger}, $e->{body});
    if ($lg =~ /^sql\.updates/ && $body =~ /^>> (\w+) database is up-to-date! Containing (\d+) new/) { $db{$1} = $2; return }
    if (%db && !$db_fertig && $lg !~ /^sql/) {
        $db_fertig = 1; $t_db = $e->{epoch};
        zeile($e->{zeit}, 'ok', 'Datenbank', scalar(keys %db) . ' Datenbanken aktuell (' . join(', ', map { $DBNAME{$_} // $_ } sort keys %db) . ')');
    }
    $rev //= $1 if $body =~ /^AzerothCore rev\. ([0-9a-f]{7})/;
    for my $w (@WELTZAHL) { $welt{$w->[1]} //= $1 if $body =~ $w->[0] }
    if ($body =~ /^(?:\[ALE\]:\s*)?Executed (\d+) Lua scripts in (\d+) ms/) {
        my ($n, $ms) = ($1, $2);
        $t_skripte = $e->{epoch};
        my @w = map { tausend($welt{$_}) . " $_" } grep { $welt{$_} } ('NPC-Vorlagen', 'NPCs', 'Objekte', 'Quests');
        zeile($e->{zeit}, 'ok', 'Welt', join(' · ', 'Spielwelt geladen', @w) . ' (' . dauer($e->{epoch} - ($t_db // $t0) - $ms / 1000) . ')');
        (my $s = sprintf('%.1f', $ms / 1000)) =~ s/\./,/;
        zeile($e->{zeit}, 'ok', 'Skripte', "$n Lua-Skripte ($s s)");
        return;
    }
    $bot_konten = $1 if $body =~ /^Found (\d+) total randombot accounts/;
    $bot_stufen = $1 if $body =~ /^Preparing destination caches for (\d+) levels/;
    if ($lg eq 'server.worldserver' && $body =~ /\(worldserver-daemon\) ready\.\.\./) { start_ende($e); return }

    if ($e->{stufe} eq 'fatal') { zeile($e->{zeit}, 'fatal', $e->{bereich}, $body); return }
    if ($e->{stufe} =~ /fehler|warnung/) {
        if (bekannt($e->{roh}) || bekannt($body)) { $bekannt_n++; return }
        my $k = schluessel($e);
        if ($neu{$k}) { $neu{$k}{n}++ } else { $neu{$k} = { %$e, n => 1 }; push @neu_reihe, $k }
        return;
    }
    # Info im Start: eigene [SW …]-Meldungen nur gezählt („Systeme bereit: …“), einzeln stehen sie in der Datei
    system_merken($e);
}
sub system_merken {
    my ($e) = @_;
    return unless $e->{eigen} && $e->{body} =~ /\S/ && gruppe_von($e->{bereich}) ne 'skripte';
    push @sys_reihe, $e->{bereich} unless $sys{ $e->{bereich} }++;
}
sub start_mehr_raus {   # „Systeme bereit“ – je Bereich einmal, in der Reihenfolge der ersten Meldung
    my ($zeit, $vorsatz) = @_;
    return unless @sys_reihe;
    my $n = 0; $n += $_ for values %sys;
    zeile($zeit, 'ok', 'Systeme', ($vorsatz // '') . scalar(@sys_reihe) . ' bereit: ' . join(', ', @sys_reihe) . " ($n Meldungen in welt.jsonl)");
    %sys = (); @sys_reihe = ();
}
sub nachlauf {   # Ladezeilen der Module kurz nach „ready…“: Fehler sammeln wie im Start, Rest nur in der Datei
    my ($e) = @_;
    if ($e->{epoch} - $t_bereit > $NACHLAUF) {
        start_mehr_raus($e->{zeit}, 'nachgeladen ');
        my @neu = grep { !$neu{$_}{gezeigt} } @neu_reihe;
        for my $k (@neu) { my $x = $neu{$k}; zeile($x->{zeit}, $x->{stufe}, $x->{bereich}, ($x->{n} > 1 ? "$x->{n}× " : '') . kurz(deutsch($x->{body}))) }
        zeile($e->{zeit}, 'warnung', 'Lagebild', scalar(@neu) . ' neue Hinweise beim Nachladen der Module') if @neu;
        $phase = 'bereit';
        return 0;
    }
    return 1 if $e->{stufe} eq 'debug';
    if ($e->{stufe} =~ /fehler|warnung/) {
        if (bekannt($e->{roh}) || bekannt($e->{body})) { $bekannt_n++; return 1 }
        my $k = schluessel($e);
        if ($neu{$k}) { $neu{$k}{n}++ } else { $neu{$k} = { %$e, n => 1 }; push @neu_reihe, $k }
        return 1;
    }
    system_merken($e) unless routine($e->{body});
    return 1;
}
sub kurz { my $t = shift; return length($t) > 260 ? substr($t, 0, 259) . '…' : $t }

sub buendel_raus {
    my ($jetzt) = @_;
    for my $ber (sort keys %buendel) {
        my $arten = $buendel{$ber};
        my @t = map { tausend($arten->{$_}) . " $_" } sort { $arten->{$b} <=> $arten->{$a} } keys %$arten;
        zeile(strftime('%H:%M:%S', localtime $jetzt), 'summe', $ber, join(' · ', @t) . ' (' . dauer($jetzt - $buendel_seit) . ')');
    }
    %buendel = ();
    $buendel_seit = $jetzt;
}

sub im_betrieb {
    my ($e) = @_;
    return if $e->{stufe} eq 'debug';
    if ($e->{logger} eq 'server.worldserver' && $e->{body} =~ /^Halting process/) {
        buendel_raus($e->{epoch}) if %buendel;
        zeile($e->{zeit}, 'halt', 'Welt', 'fährt herunter' . ($t_bereit ? ' nach ' . laufzeit($e->{epoch} - $t_bereit) . ' Betrieb' : ''));
        return;
    }
    my $body = $e->{body};
    if ($e->{stufe} eq 'info' && (my $art = routine($body))) { $buendel{ $e->{bereich} }{$art}++; return }
    # fremde Info aus Kern/Datenbank/Skripten (Lade-, Verbindungs-, Herunterfahr-Zeilen) nur in der Datei
    return if $e->{stufe} eq 'info' && !$e->{eigen} && gruppe_von($e->{bereich}) =~ /^(?:server|datenbank|skripte|status)$/;
    my $jetzt = $e->{epoch};
    if ($jetzt - $bremse_runde >= 10) {   # Wiederholungsbremse: höchstens GRENZE gleiche Meldungen je Minute
        $bremse_runde = $jetzt;
        for my $k (keys %bremse) {
            my $w = $bremse{$k};
            next if $jetzt - $w->{start} < 60;
            zeile(strftime('%H:%M:%S', localtime $jetzt), 'summe', $w->{bereich}, "$w->{weg}× weitere wie: " . deutsch($w->{body})) if $w->{weg};
            delete $bremse{$k};
        }
    }
    my $k = schluessel($e);
    my $w = $bremse{$k} //= { start => $jetzt, n => 0, weg => 0, bereich => $e->{bereich} };
    if (++$w->{n} > $GRENZE) { $w->{weg}++; $w->{body} = $body; return }
    zeile($e->{zeit}, $e->{stufe}, $e->{bereich}, kurz(deutsch($body)));
}

sub verarbeite {
    my ($l) = @_;
    return unless length $l;
    my $e = eingang($l) or return;
    return im_start($e) if $phase eq 'start';
    return if $phase eq 'nachlauf' && nachlauf($e);
    im_betrieb($e);
}

if ($opt{vorschau}) {
    open my $fh, '<:raw', $opt{vorschau} or die "$opt{vorschau}: $!\n";
    while (my $l = <$fh>) { chomp $l; verarbeite($l) }
    buendel_raus(time) if %buendel;
    exit 0;
}

my $sel = IO::Select->new(\*STDIN);
my $puffer = '';
binmode STDIN, ':raw';
while (1) {
    if ($sel->can_read(5)) {
        my $n = sysread(STDIN, my $stueck, 65536);
        last unless $n;
        $puffer .= $stueck;
        while ($puffer =~ s/^([^\n]*)\n//) { verarbeite($1) }
    }
    buendel_raus(time) if $phase ne 'start' && time - $buendel_seit >= $BUENDEL && %buendel;
}
