package Cpanel::API::Prosper202;

# UAPI's Prosper202::ask, which the page in Jupiter calls. It runs as the account.
# /usr/local/cpanel/Cpanel/API/Prosper202.pm

use strict;
use warnings;

our $VERSION = '1.0';

use Cpanel                  ();
use Cpanel::AdminBin::Call ();

# Arguments: action (install, retry or link; none only reads), domain, folder, deployment.
# Returns: answer, the JSON of p202-agent panel.
sub ask {
    my ( $args, $result ) = @_;

    my $feature = 'prosper202';
    if ( !main::hasfeature($feature) ) {
        $result->error( '_ERROR_FEATURE', $feature );
        return 0;
    }
    if ( $Cpanel::CPDATA{'DEMO'} ) {
        $result->error( '_ERROR_DEMO_MODE', $feature );
        return 0;
    }

    my %given;
    for my $name (qw(action domain folder deployment)) {
        my ($value) = $args->get($name);
        $given{$name} = $value if defined $value;
    }
    my $answer = eval { Cpanel::AdminBin::Call::call( 'Prosper202', 'Panel', 'ASK', \%given ) };
    if ( !$answer ) {
        $result->raw_error('Prosper202 did not answer on this server. Your host finds why in the error log of cPanel.');
        return 0;
    }
    $result->data( { 'answer' => $answer } );

    return 1;
}

1;
