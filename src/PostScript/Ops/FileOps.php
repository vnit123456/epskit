<?php

declare(strict_types=1);

namespace Epskit\PostScript\Ops;

use Epskit\PostScript\Access;
use Epskit\PostScript\CallbackFrame;
use Epskit\PostScript\FileFrame;
use Epskit\PostScript\Filters;
use Epskit\PostScript\Format;
use Epskit\PostScript\Interpreter;
use Epskit\PostScript\PsDict;
use Epskit\PostScript\PsError;
use Epskit\PostScript\PsFile;
use Epskit\PostScript\PsName;
use Epskit\PostScript\PsString;
use Epskit\PostScript\Scanner;

/**
 * File operators (PLRM 8.1, "File Operators"). Only in-memory files exist: the input being run, strings,
 * filters, and the %stdout / %stderr log. Any attempt to open, run, delete or rename a host file fails with
 * invalidfileaccess.
 */
final class FileOps
{
    private const HEX = '0123456789abcdefABCDEF';

    public static function install(Interpreter $vm): void
    {
        $vm->op('file', static function () use ($vm): void {
            $access = $vm->popString()->value();
            $name = $vm->popString()->value();
            $vm->o[] = match ($name) {
                '%stdout', '%stderr' => $vm->stdout(),
                '%stdin', '%lineedit', '%statementedit' => PsFile::fromString('', $name),
                default => throw new PsError('invalidfileaccess', $name),
            };
        });
        foreach (['run', 'deletefile'] as $name) {
            $vm->op($name, static function () use ($vm): void {
                $vm->pop();
                throw new PsError('invalidfileaccess');
            });
        }
        $vm->op('renamefile', static function () use ($vm): void {
            $vm->pop();
            $vm->pop();
            throw new PsError('invalidfileaccess');
        });
        $vm->op('filenameforall', static function () use ($vm): void {
            $vm->popString();
            $vm->popProc();
            $vm->popString(); // no host files are ever listed
        });
        $vm->op('currentfile', static function () use ($vm): void {
            $f = $vm->currentFile();
            if ($f === null) {
                $f = PsFile::fromString('', '%nofile');
                $f->closed = true;
            }
            $vm->push($f);
        });
        $vm->op('closefile', static function () use ($vm): void {
            $vm->popFile()->close();
        });
        $vm->op('read', static function () use ($vm): void {
            $b = $vm->popFile()->readByte();
            if ($b < 0) {
                $vm->o[] = false;
            } else {
                $vm->o[] = $b;
                $vm->o[] = true;
            }
        });
        $vm->op('readstring', static function () use ($vm): void {
            $s = $vm->popString();
            $f = $vm->popFile();
            self::writable($s);
            $data = $f->read($s->len);
            $s->write(0, $data);
            $vm->o[] = $s->sub(0, strlen($data));
            $vm->o[] = strlen($data) === $s->len;
        });
        $vm->op('readhexstring', static function () use ($vm): void {
            $s = $vm->popString();
            $f = $vm->popFile();
            self::writable($s);
            $bytes = self::readHex($f, $s->len);
            $s->write(0, $bytes);
            $vm->o[] = $s->sub(0, strlen($bytes));
            $vm->o[] = strlen($bytes) === $s->len;
        });
        $vm->op('readline', static function () use ($vm): void {
            $s = $vm->popString();
            $f = $vm->popFile();
            self::writable($s);
            $f->ensure();
            $data = $f->closed ? '' : $f->data;
            $n = strcspn($data, "\r\n", $f->pos);
            $line = substr($data, $f->pos, $n);
            if (strlen($line) > $s->len) {
                throw new PsError('rangecheck');
            }
            $p = $f->pos + $n;
            $found = $p < strlen($data);
            if ($found) {
                $p += ($data[$p] === "\r" && ($data[$p + 1] ?? '') === "\n") ? 2 : 1;
            }
            $f->pos = $p;
            $s->write(0, $line);
            $vm->o[] = $s->sub(0, strlen($line));
            $vm->o[] = $found;
        });
        $vm->op('token', static function () use ($vm): void {
            $src = $vm->pop();
            if ($src instanceof PsFile) {
                $obj = Scanner::next($vm, $src);
                if ($obj === Scanner::eof()) {
                    $vm->o[] = false;
                } else {
                    $vm->o[] = $obj;
                    $vm->o[] = true;
                }

                return;
            }
            if (!$src instanceof PsString) {
                throw new PsError('typecheck');
            }
            $r = Scanner::fromString($vm, $src->value());
            if ($r === null) {
                $vm->o[] = false;

                return;
            }
            [$obj, $pos] = $r;
            $vm->o[] = $src->sub($pos, $src->len - $pos);
            $vm->o[] = $obj;
            $vm->o[] = true;
        });
        $vm->op('write', static function () use ($vm): void {
            $b = $vm->popInt();
            $vm->popFile()->write(chr($b & 0xFF));
        });
        $vm->op('writestring', static function () use ($vm): void {
            $s = $vm->popString();
            $vm->popFile()->write($s->value());
        });
        $vm->op('writehexstring', static function () use ($vm): void {
            $s = $vm->popString();
            $vm->popFile()->write(bin2hex($s->value()));
        });
        $vm->op('bytesavailable', static function () use ($vm): void {
            $vm->o[] = $vm->popFile()->available();
        });
        $vm->op('flush', static function (): void {
        });
        $vm->op('flushfile', static function () use ($vm): void {
            $f = $vm->popFile();
            if (!$f->isWritable()) {
                $f->ensure();
                $f->pos = strlen($f->data); // discard the rest of an input file
            }
        });
        $vm->op('resetfile', static function () use ($vm): void {
            $f = $vm->popFile();
            if ($f->reusable) {
                $f->pos = 0;
            }
        });
        $vm->op('status', static function () use ($vm): void {
            $v = $vm->pop();
            if ($v instanceof PsFile) {
                $vm->o[] = !$v->closed;
            } elseif ($v instanceof PsString) {
                $vm->o[] = false; // no host files
            } else {
                throw new PsError('typecheck');
            }
        });
        $vm->op('fileposition', static function () use ($vm): void {
            $vm->o[] = $vm->popFile()->pos;
        });
        $vm->op('setfileposition', static function () use ($vm): void {
            $pos = $vm->popInt();
            $f = $vm->popFile();
            $f->ensure();
            if ($pos < 0 || $pos > strlen($f->data)) {
                throw new PsError('ioerror');
            }
            $f->pos = $pos;
        });
        $vm->op('print', static function () use ($vm): void {
            $vm->stdout()->write($vm->popString()->value());
        });
        $vm->op('=', static function () use ($vm): void {
            $vm->stdout()->write(Format::cvs($vm->pop()) . "\n");
        });
        $vm->op('==', static function () use ($vm): void {
            $vm->stdout()->write(Format::syntax($vm->pop()) . "\n");
        });
        $vm->op('stack', static function () use ($vm): void {
            foreach (array_reverse($vm->o) as $v) {
                $vm->stdout()->write(Format::cvs($v) . "\n");
            }
        });
        $vm->op('pstack', static function () use ($vm): void {
            foreach (array_reverse($vm->o) as $v) {
                $vm->stdout()->write(Format::syntax($v) . "\n");
            }
        });
        $vm->op('printobject', static function () use ($vm): void {
            $vm->pop();
            $vm->pop();
        });
        $vm->op('writeobject', static function () use ($vm): void {
            $vm->pop();
            $vm->pop();
            $vm->pop();
        });
        $vm->op('setobjectformat', static function () use ($vm): void {
            $vm->popInt();
        });
        $vm->op('currentobjectformat', static function () use ($vm): void {
            $vm->push(0);
        });
        $vm->op('echo', static function () use ($vm): void {
            $vm->popBool();
        });

        $vm->op('filter', static function () use ($vm): void {
            $name = $vm->pop();
            if (!$name instanceof PsName) {
                throw new PsError('typecheck');
            }
            $params = null;
            $subFile = null;
            if ($name->name === 'SubFileDecode' && !$vm->peek() instanceof PsDict) {
                $eod = $vm->popString()->value();
                $count = $vm->popInt();
                $subFile = [$count, $eod];
            } elseif ($vm->peek() instanceof PsDict) {
                $params = $vm->popDict();
            }
            $source = $vm->pop();
            $vm->o[] = Filters::create($vm, $source, $name->name, $params, $subFile);
        });

        $vm->op('eexec', static function () use ($vm): void {
            $src = $vm->pop();
            if ($src instanceof PsString) {
                $src = PsFile::fromString($src->value());
            }
            if (!$src instanceof PsFile) {
                throw new PsError('typecheck');
            }
            $src->ensure();
            [$plain, $map] = Filters::eexecDecrypt($src->data, $src->pos);
            $file = PsFile::fromString($plain, 'eexec');
            $file->reusable = false;
            $file->onClose = static function (PsFile $f) use ($src, $map): void {
                $src->pos = $map($f->pos);
            };
            $vm->d[] = $vm->systemdict;
            $depth = count($vm->d);
            $vm->pushFrame(new CallbackFrame(static function () use ($vm, $file, $depth): void {
                $file->close();
                if (count($vm->d) >= $depth && $vm->d[$depth - 1] === $vm->systemdict) {
                    array_splice($vm->d, $depth - 1, 1);
                }
            }));
            $vm->pushFrame(new FileFrame($file));
        });
    }

    private static function writable(PsString $s): void
    {
        if ($s->access < Access::UNLIMITED) {
            throw new PsError('invalidaccess');
        }
    }

    /**
     * Reads up to $count bytes written as hexadecimal digits (characters other than hex digits are
     * skipped; an odd final digit is padded with 0), as readhexstring does.
     */
    public static function readHex(PsFile $f, int $count): string
    {
        $f->ensure();
        $need = $count * 2;
        $digits = '';
        $data = $f->closed ? '' : $f->data;
        $len = strlen($data);
        $p = $f->pos;
        while (strlen($digits) < $need && $p < $len) {
            $p += strcspn($data, self::HEX, $p);
            $take = strspn($data, self::HEX, $p, $need - strlen($digits));
            $digits .= substr($data, $p, $take);
            $p += $take;
        }
        $f->pos = $p;
        if (strlen($digits) % 2 === 1) {
            $digits .= '0';
        }

        return (string) hex2bin($digits);
    }
}
