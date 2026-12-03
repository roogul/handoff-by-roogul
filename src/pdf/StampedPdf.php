<?php

declare(strict_types=1);

namespace roogul\handoff\pdf;

use setasign\Fpdi\Fpdi;

/**
 * FPDI with two additions that FPDF core doesn't include:
 *
 *  - rotateAt(): draw everything after this call rotated around a point (the FPDF "Rotate" technique).
 *  - setFillOpacity(): transparency for text and shapes, written as a PDF ExtGState (the FPDF
 *    "Transparency" technique).
 *
 * Both are used only for the diagonal watermark. Header and footer use neither.
 */
class StampedPdf extends Fpdi
{
    /** @var array<int, array{parms: array<string, float>, n: ?int}> Keyed by ExtGState resource number. */
    private array $extGStates = [];
    /** @var array<string, int> Maps an opacity value to its ExtGState resource number. */
    private array $extGStateByAlpha = [];
    private float $rotationAngle = 0.0;

    public function AddPage($orientation = '', $size = '', $rotation = 0)
    {
        // A rotation must be closed on the page it started on.
        $this->rotateAt(0.0, 0.0, 0.0);
        parent::AddPage($orientation, $size, $rotation);
    }

    /**
     * Rotates subsequent drawing by $angle degrees (counter-clockwise) around ($x, $y) in user units.
     * Call with an angle of 0 to end the rotation.
     */
    public function rotateAt(float $angle, float $x, float $y): void
    {
        if ($this->rotationAngle !== 0.0) {
            $this->_out('Q');
        }
        $this->rotationAngle = $angle;

        if ($angle !== 0.0) {
            $rad = deg2rad($angle);
            $c = cos($rad);
            $s = sin($rad);
            $cx = $x * $this->k;
            $cy = ($this->h - $y) * $this->k;
            $this->_out(sprintf(
                'q %.5F %.5F %.5F %.5F %.2F %.2F cm 1 0 0 1 %.2F %.2F cm',
                $c,
                $s,
                -$s,
                $c,
                $cx,
                $cy,
                -$cx,
                -$cy,
            ));
        }
    }

    /** Sets fill and stroke opacity for the following drawing. 1.0 is opaque, 0.5 is half-transparent. */
    public function setFillOpacity(float $alpha): void
    {
        $alpha = max(0.0, min(1.0, $alpha));
        $key = sprintf('%.3F', $alpha);

        if (!isset($this->extGStateByAlpha[$key])) {
            $id = count($this->extGStates) + 1;
            $this->extGStates[$id] = ['parms' => ['ca' => $alpha, 'CA' => $alpha], 'n' => null];
            $this->extGStateByAlpha[$key] = $id;
        }

        $this->_out('/GS' . $this->extGStateByAlpha[$key] . ' gs');
    }

    protected function _putresources()
    {
        // ExtGState objects must exist before the resource dictionary that refers to them.
        foreach ($this->extGStates as $id => $gs) {
            $this->_newobj();
            $this->extGStates[$id]['n'] = $this->n;
            $this->_put('<</Type /ExtGState');
            foreach ($gs['parms'] as $key => $value) {
                $this->_put('/' . $key . ' ' . $value);
            }
            $this->_put('>>');
            $this->_put('endobj');
        }

        parent::_putresources();
    }

    protected function _putresourcedict()
    {
        parent::_putresourcedict();

        if ($this->extGStates !== []) {
            $this->_put('/ExtGState <<');
            foreach ($this->extGStates as $id => $gs) {
                $this->_put('/GS' . $id . ' ' . $gs['n'] . ' 0 R');
            }
            $this->_put('>>');
        }
    }

    protected function _enddoc()
    {
        // Transparency needs PDF 1.4 or later.
        if ($this->extGStates !== [] && $this->PDFVersion < '1.4') {
            $this->PDFVersion = '1.4';
        }

        parent::_enddoc();
    }
}
