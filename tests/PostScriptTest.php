<?php

declare(strict_types=1);

namespace Epskit\Tests;

use Epskit\PostScript\Format;
use Epskit\PostScript\Interpreter;
use Epskit\PostScript\Limits;
use Epskit\PostScript\NullDevice;

/**
 * The PostScript interpreter: scanner, operators, errors, VM, files and filters. Each case runs a small
 * program and compares the operand stack, printed with == syntax, bottom to top.
 */
final class PostScriptTest extends TestCase
{
    private function run(string $code, ?Interpreter $vm = null): Interpreter
    {
        $vm ??= new Interpreter(new NullDevice());
        $vm->run($code);

        return $vm;
    }

    private function stack(string $code): string
    {
        $vm = $this->run($code);
        $this->assertNull($vm->failure, 'program failed: ' . json_encode($vm->failure));

        return implode(' ', array_map([Format::class, 'syntax'], $vm->o));
    }

    private function assertStack(string $expected, string $code): void
    {
        $this->assertSame($expected, $this->stack($code), $code);
    }

    public function testScannerNumbersNamesAndStrings(): void
    {
        $this->assertStack('1 -1 5 1.5 0.5 1.0 1000.0 0.01 255 511 10 35', '1 -1 +5 1.5 .5 1. 1e3 1E-2 16#FF 8#777 2#1010 36#Z');
        $this->assertStack('2147483647 2.14748e+09 -1', '2147483647 2147483648 16#FFFFFFFF');
        $this->assertStack('/abc abc', '/abc /abc cvx');
        $this->assertStack('(a\(b\)c) (A) (line\ncont) (tab\there) (xy)', "(a(b)c) (\\101) (line\\ncont) (tab\\there) (x\\\ny)");
        $this->assertStack('(AB@) (Man )', '<41 42 4> <~9jqo^~>');
        $this->assertStack('{1 {2} 3} [1 2] 3', "{1 {2} 3} % comment\n[1 2] << /a 1 /b 2 >> length 1 add");
        $this->assertStack('(a\nb)', "(a\r\nb)");
        $this->assertStack('true', '/x 7 def {//x} 0 get 7 eq');
    }

    public function testStackOperators(): void
    {
        $this->assertStack('2 1', '1 2 exch');
        $this->assertStack('1 2 1 2', '1 2 2 copy');
        $this->assertStack('1 2 3 1', '1 2 3 2 index');
        $this->assertStack('3 1 2', '1 2 3 3 1 roll');
        $this->assertStack('2 3 1', '1 2 3 3 -1 roll');
        $this->assertStack('-mark- 1 2 3 3', 'mark 1 2 3 counttomark');
        $this->assertStack('0', '1 2 3 clear count');
        $this->assertStack('9', 'mark 1 2 cleartomark 9');
    }

    public function testArithmeticAndRelational(): void
    {
        $this->assertStack('5 2.14748e+09 6.0 2 -1 3.5', '2 3 add 2147483647 1 add 12 2 div 7 3 idiv -7 3 mod 7 2 div');
        $this->assertStack('-2.0 3.0 -2.0 2.0 4', '-2.5 round 2.5 round -2.7 truncate 2.2 floor 4 ceiling');
        $this->assertStack('90.0 45.0 1.0 2.0', '1 0 atan 1 1 atan 90 sin 100 log');
        $this->assertStack('true false true true', '(abc) /abc eq [1] [1] eq [1] dup eq 1 1.0 eq');
        $this->assertStack('true true false', '(b) (a) gt 3 2.5 ge 1 2 gt');
        $this->assertStack('4 1 6 -1 false true', '1 2 bitshift 2 -1 bitshift 3 5 xor 0 not true not false not');
        $this->assertStack('3 3.0 /x', '3.9 cvi 3 cvr (x) cvn');
        $this->assertStack('(FF) (377) (-12)', '255 16 3 string cvrs 255 8 3 string cvrs -12 10 string cvs');
    }

    public function testControlFlow(): void
    {
        $this->assertStack('(yes) (no)', 'true {(yes)} if false {(x)} if false {(x)} {(no)} ifelse');
        $this->assertStack('0 2 4 1.0 0.5 0.0', '0 2 4 {} for 1 -0.5 0 {} for');
        $this->assertStack('6', '0 1 1 3 {add} for');
        $this->assertStack('1 1 1', '3 {1} repeat');
        $this->assertStack('5', '0 {1 add dup 5 eq {exit} if} loop');
        $this->assertStack('97 98', '(ab) {} forall');
        $this->assertStack('6', '0 [1 2 3] {add} forall');
        $this->assertStack('/a 1', '1 dict dup /a 1 put {} forall');
        $this->assertStack('1 true (after)', '1 {stop 2} stopped (after)');
        $this->assertStack('false', '{1 pop} stopped');
        $this->assertStack('true /invalidexit', '{exit} stopped $error /errorname get');
    }

    public function testErrorsRestoreOperandsAndCanBeCaught(): void
    {
        $this->assertStack('1 (a) true /typecheck', '{1 (a) add} stopped $error /errorname get');
        $this->assertStack('true /undefined', '{/nosuchname load} stopped exch pop $error /errorname get');
        $this->assertStack('/rangecheck', 'mark {(abc) 5 get} stopped cleartomark $error /errorname get');
        $this->assertStack('1 (a) true', 'errordict /typecheck {pop true} put 1 (a) add');
        $vm = $this->run('1 0 div');
        $this->assertSame('undefinedresult', $vm->failure['error'] ?? null);
        $this->assertSame('--div--', $vm->failure['command'] ?? null);
    }

    public function testDictionaries(): void
    {
        $this->assertStack('1 /k', '/d 2 dict def d (k) 1 put d /k get d {pop} forall');
        $this->assertStack('(one) true false', '/d 2 dict def d 1 (one) put d 1.0 get d 1 known d 2 known');
        $this->assertStack('5 6 true', '/x 5 def 2 dict begin /x 6 def userdict /x get x end currentdict /x known');
        $this->assertStack('7', '/y 1 def 2 dict begin /y 7 store end y');
        $this->assertStack('false', '/z 1 def userdict /z undef /z where');
        $this->assertStack('-dict- /foo 1 true /invalidaccess', '{systemdict /foo 1 put} stopped $error /errorname get');
        $this->assertStack('3', '<< /a 1 /b 2 /c 3 >> length');
    }

    public function testStringsAndArrays(): void
    {
        $this->assertStack('(hAllo)', '/s (hello) def s 1 3 getinterval 0 65 put s');
        $this->assertStack('(heLLo)', '/s (hello) def s 2 (LL) putinterval s');
        $this->assertStack('(o) (ll) (he) true', '(hello) (ll) search');
        $this->assertStack('(llo) (he) true', '(hello) (he) anchorsearch');
        $this->assertStack('(2 3) 1 true', '(1 2 3) token');
        $this->assertStack('1 2 3 [1 2 3]', '[1 2 3] aload');
        $this->assertStack('[7 8]', '7 8 2 array astore');
        $this->assertStack('[1 2 0]', '[0 0 0] dup [1 2] exch copy pop');
        $this->assertStack('packedarraytype /invalidaccess', '1 2 2 packedarray dup type exch mark exch {0 9 put} stopped cleartomark $error /errorname get');
        $this->assertStack('3 null', '3 array dup length exch 0 get');
    }

    public function testSaveRestore(): void
    {
        $this->assertStack('false (B) 1', '/d 1 dict def /s (a) def /a [1] def save d /x 1 put s 0 66 put a 0 9 put restore d /x known s a 0 get');
        $this->assertStack('2.0', 'save 2 setlinewidth currentlinewidth exch restore');
        $this->assertStack('1.0', 'save 2 setlinewidth restore currentlinewidth');
    }

    public function testBindAndTypes(): void
    {
        $this->assertStack('operatortype', '/f {add} bind def /f load 0 get type');
        $this->assertStack('true false integertype nametype true', '/x cvx xcheck /x xcheck 1 type /a type 1 type xcheck');
        $this->assertStack('false', '[1] readonly wcheck');
        $this->assertStack('3', 'systemdict /languagelevel get');
    }

    public function testInlineDataAndFilters(): void
    {
        $this->assertStack('(hello) true (next)', "currentfile 20 string readline\nhello\n(next)");
        $this->assertStack('(\253\315) (ok)', "{currentfile 2 string readhexstring pop} exec\nAB CD\n(ok)");
        $this->assertStack('(xyz) (after)', "{currentfile 0 (END) /SubFileDecode filter 10 string readstring pop} exec\nxyzEND(after)");
        $this->assertStack('(Man )', '(9jqo^~>) /ASCII85Decode filter 4 string readstring pop');
        $this->assertStack('(-----A---B)', '<800B6050220C0C8501> /LZWDecode filter 20 string readstring pop');
        $flate = strtoupper(bin2hex((string) gzcompress('deflated data')));
        $this->assertStack('(deflated data)', "<$flate> /FlateDecode filter 30 string readstring pop");
        $this->assertStack('(ab) (ab)', '(ab) /ReusableStreamDecode filter dup 2 string readstring pop exch dup resetfile 2 string readstring pop');
        $this->assertStack('(AB)', '(41 42>) /ASCIIHexDecode filter 2 string readstring pop');
    }

    public function testEexecReturnsToThePlainText(): void
    {
        foreach ([false, true] as $hex) {
            $cipher = Fixtures::eexecEncrypt("userdict begin /secret 42 def end\nmark currentfile closefile\n", $hex);
            $vm = $this->run("currentfile eexec\n" . $cipher . "\n" . str_repeat('0', 64) . "\ncleartomark\n/after secret def after");
            $this->assertNull($vm->failure, ($hex ? 'hex' : 'binary') . ' eexec: ' . json_encode($vm->failure));
            $this->assertSame('42', Format::syntax(end($vm->o)));
        }
    }

    public function testNoHostFileAccess(): void
    {
        $this->assertStack('/invalidfileaccess /invalidfileaccess /invalidfileaccess',
            'mark {(secret.txt) (r) file} stopped cleartomark $error /errorname get mark {(x.ps) run} stopped cleartomark $error /errorname get '
            . 'mark {(x) deletefile} stopped cleartomark $error /errorname get');
        $this->assertStack('false', '(anything) status');
        $vm = $this->run('(hi) print (%stdout) (w) file (!) writestring');
        $this->assertSame('hi!', $vm->output);
    }

    public function testLimits(): void
    {
        $vm = new Interpreter(new NullDevice(), new Limits(operations: 50_000));
        $vm->run('/f {f} def f');
        $this->assertSame('limit', $vm->failure['error'] ?? null);
        $vm = $this->run('/g {g 1} def g');
        $this->assertSame('execstackoverflow', $vm->failure['error'] ?? null);
        $this->assertStack('/limitcheck', 'mark {2000000000 string} stopped cleartomark $error /errorname get');
    }

    public function testGraphicsState(): void
    {
        $this->assertStack('10.0 20.0 2.0 3.0', '10 20 translate 0 0 transform initmatrix 2 3 scale 1 1 transform');
        $this->assertStack('0 1', '90 rotate 1 0 transform round cvi exch round cvi exch');
        $this->assertStack('3.0 1.0', '3 setlinewidth gsave 1 setlinewidth grestore currentlinewidth gsave 1 setlinewidth currentlinewidth grestore');
        $this->assertStack('0.7', '1 0 0 0 setcmykcolor currentgray 100 mul round 100 div');
        $this->assertStack('0.0 1.0 1.0', '[/Separation /Spot /DeviceCMYK {0 0 0}] setcolorspace 1 setcolor currentrgbcolor');
        $this->assertStack('0.0 0.0 10.0 10.0', 'newpath 0 0 moveto 10 0 lineto 10 10 lineto closepath pathbbox');
        $this->assertStack('/nocurrentpoint', 'mark {newpath currentpoint} stopped cleartomark $error /errorname get');
        $this->assertStack('true', 'newpath 0 0 10 0 90 arc pathbbox 10 sub abs 0.01 lt exch pop exch pop exch pop');
        $this->assertStack('[/DeviceRGB]', '0 0 1 setrgbcolor currentcolorspace');
    }

    public function testImagesConsumeTheirData(): void
    {
        $vm = $this->run("2 1 8 [2 0 0 1 0 0] {currentfile 2 string readhexstring pop} image\nABCD\n(after)");
        $this->assertNull($vm->failure);
        $this->assertSame(1, $vm->device instanceof NullDevice ? $vm->device->counts['image'] : 0);
        $this->assertSame('(after)', Format::syntax(end($vm->o)));
        $vm = $this->run("4 1 8 [4 0 0 1 0 0] {<0102>} false 3 colorimage (done)");
        $this->assertNull($vm->failure);
    }

    public function testFontsAndResources(): void
    {
        $this->assertStack('0.012', '/Helvetica findfont 12 scalefont setfont currentfont /FontMatrix get 0 get');
        $this->assertStack('dicttype true', '/CIDInit /ProcSet findresource type /MyProcs 1 dict /ProcSet defineresource pop /MyProcs /ProcSet resourcestatus 3 1 roll pop pop');
        $this->assertStack('/undefinedresource', 'mark {/Missing /ProcSet findresource} stopped cleartomark $error /errorname get');
        $this->assertStack('/A', '/StandardEncoding /Encoding findresource 65 get');
        $this->assertStack('true', '/F 10 dict dup begin /FontType 3 def /FontMatrix [1 0 0 1 0 0] def end definefont /FID known');
    }
}
