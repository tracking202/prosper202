package Cpanel::Admin::Modules::Prosper202::Panel;

# cPanel runs this as root, for the account it signed in. All it does is ask p202-agent, which only calls out.
# /var/cpanel/perl/Cpanel/Admin/Modules/Prosper202/Panel.pm

use strict;
use warnings;

use parent 'Cpanel::Admin::Base';

use constant _actions => ('ASK');

my $AGENT = '/usr/local/bin/p202-agent';
my $MOST  = 1_048_576;

# Any account may call this directly, with anything in it.
sub ASK {
    my ( $self, $given ) = @_;

    $self->cpuser_has_feature_or_die('prosper202');
    my @options = ( '--account=' . $self->get_caller_username() );
    die "ASK takes one hash\n" if ref $given ne 'HASH';
    for my $name (qw(action domain folder deployment)) {
        my $value = $given->{$name};
        next if !defined $value || $value eq '';
        $value =~ m/\A([a-z0-9][a-z0-9._-]{0,252})\z/ or die "$name is not one\n";
        push @options, "--$name=$1";
    }
    $self->verify_that_cpuser_owns_domain( $given->{'domain'} ) if length( $given->{'domain'} // '' );

    local %ENV = ( 'PATH' => '/usr/bin:/bin' );
    local $SIG{'CHLD'} = 'DEFAULT';
    open( my $agent, '-|', $AGENT, 'panel', @options ) or die "p202-agent could not be started: $!\n";
    my $answer = '';
    while ( read( $agent, my $part, 65_536 ) ) {
        $answer .= $part;
        die "p202-agent said too much\n" if length($answer) > $MOST;
    }
    close($agent) or die "p202-agent ended with status $?\n";

    return $answer;
}

1;
