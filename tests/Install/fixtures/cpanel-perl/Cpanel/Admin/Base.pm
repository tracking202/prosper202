package Cpanel::Admin::Base;
# The documented methods an admin module may use; the account is the environment's.
use strict;
use warnings;
sub new { return bless {}, shift }
sub get_caller_username { return $ENV{'FAKE_ACCOUNT'} }
sub cpuser_has_feature_or_die { die "no feature $_[1]\n" if $ENV{'FAKE_NO_FEATURE'}; return }

sub verify_that_cpuser_owns_domain {
    my ( $self, $domain ) = @_;
    die "not the owner\n" if !grep { $_ eq $domain } split m/,/, $ENV{'FAKE_DOMAINS'};
    return;
}
1;
