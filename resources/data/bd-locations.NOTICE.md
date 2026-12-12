# bd-locations.json

Divisions → districts → upazilas of Bangladesh (8 / 64 / 495), with English names, Bangla names and BBS codes.
Used by `App\Support\Locations` and `GET /api/locations` (backend plan §1.5).

Generated on 2026-12-12 from the `divisions`, `districts` and `upazilas` files of
[nuhil/bangladesh-geocode](https://github.com/nuhil/bangladesh-geocode) (based on Bangladesh Bureau of Statistics geocodes):
names trimmed, sorted by English name, `url` / `lat` / `lon` / internal ids dropped. No names were changed.

Users' `division`, `district` and `upazila` columns store the English `name`.
Renaming a place here would make existing users' values invalid, so add a data migration if that is ever needed.

## Licence of the source data

The MIT License (MIT)

Copyright (c) 2014 Nuhil Mehdy

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all
copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
SOFTWARE.
