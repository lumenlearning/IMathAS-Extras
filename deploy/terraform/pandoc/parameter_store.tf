locals {
  # Hosts html2docx.php may fetch images from (pandoc/remoteimages.php): the OHM
  # host and OHM S3 bucket for each OHM environment that posts to this pandoc
  # environment. OHM dev and staging both post to pandoc staging.
  image_host_allowlist = {
    dev     = "ohm-dev.preprod.ludev.team,ohm-stg.preprod.ludev.team,lumom-stg-website-data.s3.amazonaws.com"
    staging = "ohm-dev.preprod.ludev.team,ohm-stg.preprod.ludev.team,lumom-stg-website-data.s3.amazonaws.com"
    prod    = "ohm.lumenlearning.com,ohm-website-data.s3.amazonaws.com"
  }
}

resource "aws_ssm_parameter" "IMAGE_HOST_ALLOWLIST" {
  name  = "${local.parameter_store_prefix}/IMAGE_HOST_ALLOWLIST"
  type  = "String"
  value = local.image_host_allowlist[var.environment] # initial value only, updates not handled in terraform

  lifecycle {
    ignore_changes = [value]
  }
}
