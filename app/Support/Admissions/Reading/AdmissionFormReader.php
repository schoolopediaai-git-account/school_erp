<?php

namespace App\Support\Admissions\Reading;

/**
 * Reads the answers off a scanned paper admission form.
 *
 * The Claude implementation is the real one; FakeAdmissionFormReader stands
 * in for it in the tests, which never call the real API. Anything that can
 * read a page and answer in ReadResult's shape can take its place.
 */
interface AdmissionFormReader
{
    /** Whether this reader can be used at all (a key is configured). */
    public function isConfigured(): bool;

    /**
     * @param  list<ScanFile>  $pages  the scan, in page order
     *
     * @throws ScanReadFailed
     */
    public function read(array $pages): ReadResult;
}
