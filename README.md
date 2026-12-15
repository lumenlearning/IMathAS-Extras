# IMathAS-Extras
Supplemental code related to IMathAS

## pandoc server
This is used by the "Convert to Word" print version option in IMathAS.

Note: 
* pandoc needs to be installed on the server at `/usr/bin/pandoc`, as an upstream
  release build, version 3.5 or later (`docker/Dockerfile-pandoc` installs a pinned
  release). `html2docx.php` runs pandoc with `--sandbox`, so pandoc reads no files
  and fetches no URLs other than its input. Debian's pandoc package does not work
  in sandbox mode, and releases before 3.5 also drop `data:` URI images.
* Because of the sandbox, images must be embedded in the HTML as `data:` URIs.
  `html2docx.php` embeds its generated graphs that way, and `remoteimages.php`
  fetches and embeds `https` images whose host is listed in the
  `IMAGE_HOST_ALLOWLIST` environment variable (comma-separated hostnames, exact
  match, default port, no redirects). In AWS it comes from the
  `/lumen-services/{region}/{env}/pandoc/IMAGE_HOST_ALLOWLIST` parameter
  (`deploy/terraform/pandoc/parameter_store.tf`). Other images are replaced by
  their alt text.
* the imgs subdirectory needs to be writable by the web server.
* the ../datatmp/ directory needs to be writable by the web server.
* you do not need uniconvertor. That was an experiment that didn't work.
* PHP needs the zip extension: tables with the `table-borders` class get cell
  borders, and tables with the `table-full-width` class get a 6.25 in (9000
  twip) column grid instead of pandoc's 5.5 in, keeping the proportions set by
  their `<col width="N%">` elements. `docxtableborders.php` makes both changes
  to the .docx after pandoc writes it. Without zip, those tables are borderless
  and 5.5 in wide.
* A graph `<embed>` with `data-docx-scale="S"` (more than 0, at most 1) is
  still drawn at full size but shown at S times that size, so a graph can fit
  its table column and keep readable labels. A new attribute on a graph
  `<embed>` must not contain `width`, `height`, `style` or `alt` in its name:
  `html2docx.php` looks for those anywhere in the tag.

## livepoll server
This sets up a websocket server to enable the LivePoll feature in IMathAS.

* Create a directory and copy into it index.js and package.json
* Go into the directory and run `npm install`
* Create a `certs` subdirectory

The code is set up to run on SSL, so you'll need to put your SSL keys in the
directory indicated in the code. Also change the livepollpassword value.

To setup the SSL
* Follow the instructions on the Certbot website on how to get a certificate.
  Note that this will require having a regular (Apache, etc) webserver running
  as well.
* Copy `livepoll.sh` into `/etc/letsencrypt/renewal-hooks/deploy/`, and edit it
  so the `livepoll_cert_root` is the path to the `certs` directory you created
  earlier.  Make sure to `chmod a+x livepoll.sh`.
* You may have to manually copy and chmod the certificates into the directory
  the first time.  The script above should handle updating it when the certs
  renew.

To keep the server running in the background, you'll need to set up some kind
of autostart config.  
* Copy `livepoll.service` to `/lib/systemd/system/`, editing the `ExecStart` 
  path as needed.
* Start the server using `sudo systemctl start livepoll`

Once set up, put `$CFG['GEN']['livepollserver'] = 'your.server.com'` and
`$CFG['GEN']['livepollpassword'] = 'yourpassword'` in your IMathAS config.php.

Note that the livepoll server runs on port 3000, so make sure your server is
set to allow connections on port 3000.

## mmltex
This script will attempt to convert all the `<math>` tags in an HTML document
to Wordpress-style latex tags using an xsl transform
